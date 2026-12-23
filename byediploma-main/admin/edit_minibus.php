<?php
session_start();
require_once '../config/database.php';

// Check if user is logged in and is an admin
if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'admin') {
    header("Location: ../login.php");
    exit();
}

// Check if minibus ID is provided
if (!isset($_GET['id'])) {
    header("Location: manage_minibuses.php");
    exit();
}

$minibus_id = (int)$_GET['id'];

// Get minibus details
$stmt = $pdo->prepare("
    SELECT m.*, GROUP_CONCAT(mi.image_path ORDER BY mi.display_order) as images
    FROM minibuses m
    LEFT JOIN minibus_images mi ON m.id = mi.minibus_id
    WHERE m.id = ?
    GROUP BY m.id
");
$stmt->execute([$minibus_id]);
$minibus = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$minibus) {
    header("Location: manage_minibuses.php");
    exit();
}

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        // Start transaction
        $pdo->beginTransaction();

        // Validate required fields
        if (empty($_POST['name']) || empty($_POST['capacity']) || empty($_POST['price_per_30min'])) {
            throw new Exception("Please fill in all required fields");
        }

        // Update minibus details
        $stmt = $pdo->prepare("
            UPDATE minibuses 
            SET name = ?, 
                capacity = ?, 
                price_per_30min = ?,
                status = ?,
                updated_at = CURRENT_TIMESTAMP
            WHERE id = ?
        ");
        
        $stmt->execute([
            $_POST['name'],
            $_POST['capacity'],
            $_POST['price_per_30min'],
            $_POST['status'],
            $minibus_id
        ]);

        // Handle image uploads
        if (!empty($_FILES['images']['name'][0])) {
            $upload_dir = '../assets/images/minibuses/';
            $allowed_types = ['image/jpeg', 'image/png', 'image/jpg'];
            $max_size = 5 * 1024 * 1024; // 5MB

            // Delete old images if requested
            if (isset($_POST['delete_images']) && is_array($_POST['delete_images'])) {
                foreach ($_POST['delete_images'] as $image_id) {
                    // Get image path before deleting
                    $stmt = $pdo->prepare("SELECT image_path FROM minibus_images WHERE id = ?");
                    $stmt->execute([$image_id]);
                    $old_image = $stmt->fetch(PDO::FETCH_ASSOC);

                    if ($old_image) {
                        // Delete from database
                        $stmt = $pdo->prepare("DELETE FROM minibus_images WHERE id = ?");
                        $stmt->execute([$image_id]);

                        // Delete file
                        $file_path = '../' . $old_image['image_path'];
                        if (file_exists($file_path)) {
                            unlink($file_path);
                        }
                    }
                }
            }

            // Upload new images
            foreach ($_FILES['images']['tmp_name'] as $key => $tmp_name) {
                if ($_FILES['images']['error'][$key] === UPLOAD_ERR_OK) {
                    $file_type = $_FILES['images']['type'][$key];
                    $file_size = $_FILES['images']['size'][$key];

                    if (!in_array($file_type, $allowed_types)) {
                        throw new Exception("Invalid file type. Only JPG, JPEG, and PNG files are allowed.");
                    }

                    if ($file_size > $max_size) {
                        throw new Exception("File size exceeds the maximum limit of 5MB.");
                    }

                    $file_name = uniqid() . '_' . $_FILES['images']['name'][$key];
                    $file_path = $upload_dir . $file_name;

                    if (move_uploaded_file($tmp_name, $file_path)) {
                        // Get the next display order
                        $stmt = $pdo->prepare("SELECT MAX(display_order) as max_order FROM minibus_images WHERE minibus_id = ?");
                        $stmt->execute([$minibus_id]);
                        $result = $stmt->fetch(PDO::FETCH_ASSOC);
                        $display_order = ($result['max_order'] ?? 0) + 1;

                        // Insert image record
                        $stmt = $pdo->prepare("
                            INSERT INTO minibus_images (minibus_id, image_path, display_order) 
                            VALUES (?, ?, ?)
                        ");
                        $stmt->execute([
                            $minibus_id,
                            'assets/images/minibuses/' . $file_name,
                            $display_order
                        ]);
                    } else {
                        throw new Exception("Failed to upload image.");
                    }
                }
            }
        }

        // Commit transaction
        $pdo->commit();
        
        $_SESSION['success_message'] = "Minibus updated successfully.";
        header("Location: edit_minibus.php?id=" . $minibus_id);
        exit();

    } catch (Exception $e) {
        // Only rollback if there is an active transaction
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $_SESSION['error_message'] = $e->getMessage();
    }
}

// Get current images
$stmt = $pdo->prepare("SELECT * FROM minibus_images WHERE minibus_id = ? ORDER BY display_order");
$stmt->execute([$minibus_id]);
$images = $stmt->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit Minibus - Safari Minibus Rentals</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.7.2/font/bootstrap-icons.css">
    <link rel="stylesheet" href="../assets/css/style.css">
</head>
<body>
    <!-- Navigation -->
    <nav class="navbar navbar-expand-lg navbar-dark bg-primary">
        <div class="container">
            <a class="navbar-brand" href="../index.php">Safari Minibus Rentals</a>
            <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav">
                <span class="navbar-toggler-icon"></span>
            </button>
            <div class="collapse navbar-collapse" id="navbarNav">
                <ul class="navbar-nav ms-auto">
                    <li class="nav-item">
                        <a class="nav-link" href="dashboard.php">Dashboard</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="manage_minibuses.php">Manage Minibuses</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="manage_bookings.php">Manage Bookings</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="../logout.php">Logout</a>
                    </li>
                </ul>
            </div>
        </div>
    </nav>

    <!-- Edit Minibus Form -->
    <div class="container my-5">
        <div class="row">
            <div class="col-md-8 mx-auto">
                <div class="card">
                    <div class="card-body">
                        <h2 class="text-center mb-4">Edit Minibus</h2>
                        
                        <?php if (isset($_SESSION['success_message'])): ?>
                            <div class="alert alert-success">
                                <?php 
                                echo $_SESSION['success_message'];
                                unset($_SESSION['success_message']);
                                ?>
                            </div>
                        <?php endif; ?>

                        <?php if (isset($_SESSION['error_message'])): ?>
                            <div class="alert alert-danger">
                                <?php 
                                echo $_SESSION['error_message'];
                                unset($_SESSION['error_message']);
                                ?>
                            </div>
                        <?php endif; ?>

                        <form action="" method="POST" enctype="multipart/form-data">
                            <div class="mb-3">
                                <label for="name" class="form-label">Name</label>
                                <input type="text" class="form-control" id="name" name="name" value="<?php echo htmlspecialchars($minibus['name']); ?>" required>
                            </div>

                            <div class="mb-3">
                                <label for="capacity" class="form-label">Capacity (passengers)</label>
                                <input type="number" class="form-control" id="capacity" name="capacity" value="<?php echo htmlspecialchars($minibus['capacity']); ?>" required>
                            </div>

                            <div class="mb-3">
                                <label for="price_per_30min" class="form-label">Price per 30 minutes (TZS)</label>
                                <input type="number" class="form-control" id="price_per_30min" name="price_per_30min" value="<?php echo htmlspecialchars($minibus['price_per_30min']); ?>" required>
                            </div>

                            <div class="mb-3">
                                <label for="status" class="form-label">Status</label>
                                <select class="form-select" id="status" name="status" required>
                                    <option value="available" <?php echo $minibus['status'] === 'available' ? 'selected' : ''; ?>>Available</option>
                                    <option value="maintenance" <?php echo $minibus['status'] === 'maintenance' ? 'selected' : ''; ?>>Maintenance</option>
                                    <option value="unavailable" <?php echo $minibus['status'] === 'unavailable' ? 'selected' : ''; ?>>Unavailable</option>
                                </select>
                            </div>

                            <div class="mb-3">
                                <label class="form-label">Current Images</label>
                                <div class="row">
                                    <?php foreach ($images as $image): ?>
                                    <div class="col-md-4 mb-3">
                                        <div class="card">
                                            <img src="../<?php echo htmlspecialchars($image['image_path']); ?>" class="card-img-top" alt="Minibus Image">
                                            <div class="card-body">
                                                <div class="form-check">
                                                    <input class="form-check-input" type="checkbox" name="delete_images[]" value="<?php echo $image['id']; ?>" id="delete_<?php echo $image['id']; ?>">
                                                    <label class="form-check-label" for="delete_<?php echo $image['id']; ?>">
                                                        Delete
                                                    </label>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                    <?php endforeach; ?>
                                </div>
                            </div>

                            <div class="mb-3">
                                <label for="images" class="form-label">Add New Images</label>
                                <input type="file" class="form-control" id="images" name="images[]" multiple accept="image/*">
                                <small class="text-muted">You can select multiple images. Maximum file size: 5MB. Allowed formats: JPG, JPEG, PNG</small>
                            </div>

                            <div class="d-grid gap-2">
                                <button type="submit" class="btn btn-primary">Update Minibus</button>
                                <a href="minibuses.php" class="btn btn-secondary">Cancel</a>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html> 