<?php
session_start();
require_once '../config/database.php';

// Debug session information
error_log("Session data: " . print_r($_SESSION, true));

// Check if user is logged in and is admin
if (!isset($_SESSION['user_id'])) {
    error_log("User not logged in");
    header("Location: ../login.php");
    exit();
}

if (!isset($_SESSION['user_role']) || $_SESSION['user_role'] !== 'admin') {
    error_log("User role check failed. Role: " . ($_SESSION['user_role'] ?? 'not set'));
    header("Location: ../login.php");
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $pdo->beginTransaction();

        // Validate required fields
        if (empty($_POST['name']) || empty($_POST['capacity']) || empty($_POST['price_per_30min'])) {
            throw new Exception("Please fill in all required fields");
        }

        // Insert new minibus
        $stmt = $pdo->prepare("
            INSERT INTO minibuses (name, capacity, price_per_30min, features, driver_id)
            VALUES (?, ?, ?, ?, ?)
        ");
        
        $features = !empty($_POST['features']) ? json_encode($_POST['features']) : null;
        $driver_id = !empty($_POST['driver_id']) ? $_POST['driver_id'] : null;
        
        $stmt->execute([
            $_POST['name'],
            $_POST['capacity'],
            $_POST['price_per_30min'],
            $features,
            $driver_id
        ]);

        $minibus_id = $pdo->lastInsertId();

        // Handle image upload
        if (!empty($_FILES['images']['name'][0])) {
            $upload_dir = '../assets/images/minibuses/';
            if (!file_exists($upload_dir)) {
                mkdir($upload_dir, 0777, true);
            }

            foreach ($_FILES['images']['tmp_name'] as $key => $tmp_name) {
                if ($_FILES['images']['error'][$key] === UPLOAD_ERR_OK) {
                    $file_name = $_FILES['images']['name'][$key];
                    $file_ext = strtolower(pathinfo($file_name, PATHINFO_EXTENSION));
                    
                    // Validate file type
                    $allowed_types = ['jpg', 'jpeg', 'png', 'gif'];
                    if (!in_array($file_ext, $allowed_types)) {
                        throw new Exception("Invalid file type. Only JPG, JPEG, PNG, and GIF files are allowed.");
                    }
                    
                    $new_file_name = uniqid() . '.' . $file_ext;
                    $file_path = $upload_dir . $new_file_name;

                    if (move_uploaded_file($tmp_name, $file_path)) {
                        $stmt = $pdo->prepare("
                            INSERT INTO minibus_images (minibus_id, image_path, display_order)
                            VALUES (?, ?, ?)
                        ");
                        $stmt->execute([$minibus_id, 'assets/images/minibuses/' . $new_file_name, $key]);
                    } else {
                        throw new Exception("Failed to upload image: " . $file_name);
                    }
                }
            }
        }

        $pdo->commit();
        
        $_SESSION['success_message'] = "Minibus added successfully!";
        header("Location: minibuses.php");
        exit();

    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        
        $_SESSION['error_message'] = $e->getMessage();
        header("Location: minibuses.php");
        exit();
    }
} else {
    header("Location: minibuses.php");
    exit();
} 