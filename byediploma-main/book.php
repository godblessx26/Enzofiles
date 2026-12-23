<?php
session_start();
require_once 'config/database.php';

// Check if user is logged in
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

// Check if minibus ID is provided
if (!isset($_GET['id'])) {
    header("Location: index.php");
    exit();
}

$minibus_id = (int)$_GET['id'];
$selected_date = $_GET['date'] ?? date('Y-m-d');

// Get minibus details
$stmt = $pdo->prepare("
    SELECT m.*, d.name as driver_name, d.phone as driver_phone,
           GROUP_CONCAT(mi.image_path ORDER BY mi.display_order) as images
    FROM minibuses m 
    LEFT JOIN drivers d ON m.driver_id = d.id
    LEFT JOIN minibus_images mi ON m.id = mi.minibus_id 
    WHERE m.id = ? AND m.status = 'available'
    GROUP BY m.id
");
$stmt->execute([$minibus_id]);
$minibus = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$minibus) {
    header("Location: index.php");
    exit();
}

$images = $minibus['images'] ? explode(',', $minibus['images']) : ['assets/images/default-minibus.jpg'];
$features = json_decode($minibus['features'] ?? '[]', true);

$error_message = '';
$success_message = '';

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        // Validate required fields
        if (empty($_POST['start_date']) || empty($_POST['pickup_time']) || 
            empty($_POST['dropoff_date']) || empty($_POST['dropoff_time']) ||
            empty($_POST['pickup_location']) || empty($_POST['dropoff_location'])) {
            throw new Exception("Please fill in all required fields");
        }

        // Validate locations are not default
        if ($_POST['pickup_location'] === 'Dar es Salaam, Tanzania' || 
            $_POST['dropoff_location'] === 'Dar es Salaam, Tanzania') {
            throw new Exception("Please select specific pickup and dropoff locations on the map");
        }

        // Validate coordinates are not default
        if ($_POST['pickup_latitude'] === '-6.7924' && $_POST['pickup_longitude'] === '39.2083') {
            throw new Exception("Please select a specific pickup location on the map");
        }
        if ($_POST['dropoff_latitude'] === '-6.7924' && $_POST['dropoff_longitude'] === '39.2083') {
            throw new Exception("Please select a specific dropoff location on the map");
        }

        $start_date = $_POST['start_date'];
        $pickup_time = $_POST['pickup_time'];
        $dropoff_date = $_POST['dropoff_date'];
        $dropoff_time = $_POST['dropoff_time'];
        
        // Calculate duration in minutes
        $pickup = new DateTime($start_date . ' ' . $pickup_time);
        $dropoff = new DateTime($dropoff_date . ' ' . $dropoff_time);
        $duration = $pickup->diff($dropoff);
        $duration_minutes = ($duration->days * 24 * 60) + ($duration->h * 60) + $duration->i;
        
        // Calculate total price based on 30-minute intervals
        $price_per_30min = $minibus['price_per_30min'];
        $total_price = ceil($duration_minutes / 30) * $price_per_30min;

        // Check if minibus is available for the selected dates
        $stmt = $pdo->prepare("
            SELECT b.*, u.name as booked_by_name, u.phone as booked_by_phone
            FROM bookings b
            JOIN users u ON b.user_id = u.id
            WHERE b.minibus_id = ? 
            AND b.status != 'cancelled'
            AND (
                (b.start_date <= ? AND b.end_date >= ?) OR
                (b.start_date <= ? AND b.end_date >= ?) OR
                (b.start_date >= ? AND b.end_date <= ?)
            )
        ");
        $stmt->execute([
            $minibus_id, 
            $start_date, $start_date,
            $dropoff_date, $dropoff_date,
            $start_date, $dropoff_date
        ]);
        $existing_booking = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($existing_booking) {
            // Format the dates for better readability
            $existing_start = date('M d, Y', strtotime($existing_booking['start_date']));
            $existing_end = date('M d, Y', strtotime($existing_booking['end_date']));
            $existing_time = date('h:i A', strtotime($existing_booking['pickup_time']));
            
            $error_message = "This minibus is already booked for your selected dates. Here are the details:<br><br>";
            $error_message .= "<strong>Booked by:</strong> " . htmlspecialchars($existing_booking['booked_by_name']) . "<br>";
            $error_message .= "<strong>Dates:</strong> " . $existing_start . " to " . $existing_end . "<br>";
            $error_message .= "<strong>Pickup Time:</strong> " . $existing_time . "<br><br>";
            $error_message .= "Please try:<br>";
            $error_message .= "1. Selecting different dates<br>";
            $error_message .= "2. Choosing a different minibus<br>";
            $error_message .= "3. Contacting us for assistance";
            
            throw new Exception($error_message);
        }

        // Create booking
        $stmt = $pdo->prepare("
            INSERT INTO bookings (
                user_id, minibus_id, driver_id, 
                start_date, end_date, pickup_time, dropoff_time,
                total_price, duration_minutes,
                pickup_location, pickup_latitude, pickup_longitude,
                dropoff_location, dropoff_latitude, dropoff_longitude,
                status
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending')
        ");
        
        $stmt->execute([
            $_SESSION['user_id'],
            $minibus_id,
            $minibus['driver_id'],
            $start_date,
            $dropoff_date,
            $pickup_time,
            $dropoff_time,
            $total_price,
            $duration_minutes,
            $_POST['pickup_location'],
            $_POST['pickup_latitude'],
            $_POST['pickup_longitude'],
            $_POST['dropoff_location'],
            $_POST['dropoff_latitude'],
            $_POST['dropoff_longitude']
        ]);

        $success_message = "Booking request submitted successfully! We will contact you shortly to confirm your booking.";
    } catch (Exception $e) {
        $error_message = $e->getMessage();
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Book Minibus - Safari Minibus Rentals</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.7.2/font/bootstrap-icons.css">
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
    <link rel="stylesheet" href="https://unpkg.com/leaflet-control-geocoder/dist/Control.Geocoder.css" />
    <link rel="stylesheet" href="assets/css/style.css">
    <style>
        .booking-summary {
            background-color: #f8f9fa;
            padding: 1.5rem;
            border-radius: 8px;
            margin-bottom: 2rem;
        }
        .feature-item {
            display: flex;
            align-items: center;
            gap: 10px;
            margin-bottom: 10px;
        }
        .feature-icon {
            font-size: 1.5rem;
            color: #0d6efd;
        }
        .price-tag {
            font-size: 1.5rem;
            font-weight: bold;
            color: #198754;
        }
        .map-container {
            height: 300px;
            margin-bottom: 20px;
            border-radius: 8px;
            overflow: hidden;
            border: 1px solid #ddd;
            position: relative;
        }
        #pickupMap, #dropoffMap {
            height: 100%;
            width: 100%;
            z-index: 1;
        }
        .leaflet-control-geocoder {
            margin-top: 10px;
            margin-right: 10px;
            width: 100%;
            max-width: 100%;
        }
        .leaflet-control-geocoder-form {
            display: block;
            width: 100%;
        }
        .leaflet-control-geocoder-form input {
            width: 100%;
            padding: 8px;
            border: 1px solid #ddd;
            border-radius: 4px;
        }
        .map-label {
            position: absolute;
            top: 10px;
            left: 10px;
            z-index: 1000;
            background: white;
            padding: 5px 10px;
            border-radius: 4px;
            box-shadow: 0 2px 5px rgba(0,0,0,0.2);
            font-weight: bold;
        }
    </style>
</head>
<body>
    <!-- Navigation -->
    <nav class="navbar navbar-expand-lg navbar-dark bg-primary">
        <div class="container">
            <a class="navbar-brand" href="index.php">Safari Minibus Rentals</a>
            <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav">
                <span class="navbar-toggler-icon"></span>
            </button>
            <div class="collapse navbar-collapse" id="navbarNav">
                <ul class="navbar-nav ms-auto">
                    <li class="nav-item">
                        <a class="nav-link" href="index.php">Home</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="services.php">Our Services</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="about.php">About Us</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="bookings.php">My Bookings</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="profile.php">My Profile</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="logout.php">Logout</a>
                    </li>
                </ul>
            </div>
        </div>
    </nav>

    <!-- Booking Content -->
    <div class="container my-5">
        <div class="row">
            <!-- Minibus Details -->
            <div class="col-lg-8">
                <div class="card mb-4">
                    <div class="card-body">
                        <h2 class="card-title mb-4"><?php echo htmlspecialchars($minibus['name']); ?></h2>
                        
                        <!-- Image Carousel -->
                        <div id="minibusCarousel" class="carousel slide mb-4" data-bs-ride="carousel">
                            <div class="carousel-inner">
                                <?php foreach($images as $index => $image): ?>
                                <div class="carousel-item <?php echo $index === 0 ? 'active' : ''; ?>">
                                    <img src="<?php echo htmlspecialchars($image); ?>" class="d-block w-100" alt="Minibus" style="height: 400px; object-fit: cover;">
                                </div>
                                <?php endforeach; ?>
                            </div>
                            <button class="carousel-control-prev" type="button" data-bs-target="#minibusCarousel" data-bs-slide="prev">
                                <span class="carousel-control-prev-icon" aria-hidden="true"></span>
                                <span class="visually-hidden">Previous</span>
                            </button>
                            <button class="carousel-control-next" type="button" data-bs-target="#minibusCarousel" data-bs-slide="next">
                                <span class="carousel-control-next-icon" aria-hidden="true"></span>
                                <span class="visually-hidden">Next</span>
                            </button>
                        </div>

                        <!-- Features -->
                        <div class="mb-4">
                            <h4>Features</h4>
                            <div class="feature-item">
                                <i class="bi bi-people feature-icon"></i>
                                <span>Capacity: <?php echo htmlspecialchars($minibus['capacity']); ?> passengers</span>
                            </div>
                            <?php if($minibus['driver_name']): ?>
                            <div class="feature-item">
                                <i class="bi bi-person-badge feature-icon"></i>
                                <span>Driver: <?php echo htmlspecialchars($minibus['driver_name']); ?></span>
                            </div>
                            <?php endif; ?>
                            <?php if(!empty($features)): ?>
                                <?php foreach($features as $feature): ?>
                                <div class="feature-item">
                                    <i class="bi bi-check-circle-fill feature-icon"></i>
                                    <span><?php echo htmlspecialchars($feature); ?></span>
                                </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Booking Form -->
            <div class="col-lg-4">
                <div class="card">
                    <div class="card-body">
                        <h3 class="card-title mb-4">Book This Minibus</h3>

                        <?php if ($error_message): ?>
                            <div class="alert alert-danger">
                                <?php 
                                    // Check if the error message contains HTML (our custom booking conflict message)
                                    if (strpos($error_message, '<br>') !== false) {
                                        echo $error_message;
                                    } else {
                                        echo htmlspecialchars($error_message);
                                    }
                                ?>
                            </div>
                        <?php endif; ?>

                        <?php if ($success_message): ?>
                            <div class="alert alert-success"><?php echo $success_message; ?></div>
                        <?php else: ?>
                            <form method="POST" action="">
                                <div class="row mb-3">
                                    <div class="col-md-6">
                                        <label for="start_date" class="form-label">Start Date</label>
                                        <input type="date" class="form-control" id="start_date" name="start_date" 
                                               value="2025-05-29" 
                                               min="<?php echo date('Y-m-d'); ?>" required>
                                    </div>
                                    <div class="col-md-6">
                                        <label for="pickup_time" class="form-label">Pickup Time</label>
                                        <select class="form-select" id="pickup_time" name="pickup_time" required>
                                            <option value="">Select Time</option>
                                        </select>
                                    </div>
                                </div>

                                <!-- Pickup Details -->
                                <div class="mb-4">
                                    <label for="pickup_location" class="form-label">Pickup Point Details</label>
                                    <div class="map-container">
                                        <div class="map-label">Pickup Location</div>
                                        <div id="pickupMap"></div>
                                    </div>
                                    <input type="text" class="form-control mt-2" id="pickup_location" name="pickup_location" 
                                           value="Dar es Salaam, Tanzania" required>
                                    <input type="hidden" id="pickup_latitude" name="pickup_latitude" value="-6.7924">
                                    <input type="hidden" id="pickup_longitude" name="pickup_longitude" value="39.2083">
                                    <small class="text-muted">Click on the map or search to set your pickup location</small>
                                </div>

                                <!-- Dropoff Date and Time -->
                                <div class="row mb-3">
                                    <div class="col-md-6">
                                        <label for="dropoff_date" class="form-label">Dropoff Date</label>
                                        <input type="date" class="form-control" id="dropoff_date" name="dropoff_date" 
                                               value="2025-05-29" 
                                               min="<?php echo date('Y-m-d'); ?>" required>
                                    </div>
                                    <div class="col-md-6">
                                        <label for="dropoff_time" class="form-label">Dropoff Time</label>
                                        <select class="form-select" id="dropoff_time" name="dropoff_time" required>
                                            <option value="">Select Time</option>
                                        </select>
                                    </div>
                                </div>

                                <!-- Dropoff Details -->
                                <div class="mb-4">
                                    <label for="dropoff_location" class="form-label">Dropoff Point Details</label>
                                    <div class="map-container">
                                        <div class="map-label">Dropoff Location</div>
                                        <div id="dropoffMap"></div>
                                    </div>
                                    <input type="text" class="form-control mt-2" id="dropoff_location" name="dropoff_location" 
                                           value="Dar es Salaam, Tanzania" required>
                                    <input type="hidden" id="dropoff_latitude" name="dropoff_latitude" value="-6.7924">
                                    <input type="hidden" id="dropoff_longitude" name="dropoff_longitude" value="39.2083">
                                    <small class="text-muted">Click on the map or search to set your dropoff location</small>
                                </div>

                                <div class="booking-summary">
                                    <h3>Booking Summary</h3>
                                    <div class="summary-details">
                                        <p><strong>Minibus:</strong> <?php echo htmlspecialchars($minibus['name']); ?></p>
                                        <p><strong>Capacity:</strong> <?php echo htmlspecialchars($minibus['capacity']); ?> passengers</p>
                                        <p><strong>Pickup Date:</strong> <span id="summary-pickup-date"></span></p>
                                        <p><strong>Pickup Time:</strong> <span id="summary-pickup-time"></span></p>
                                        <p><strong>Dropoff Date:</strong> <span id="summary-dropoff-date"></span></p>
                                        <p><strong>Dropoff Time:</strong> <span id="summary-dropoff-time"></span></p>
                                        <p><strong>Pickup Location:</strong> <span id="summary-pickup-location"></span></p>
                                        <p><strong>Dropoff Location:</strong> <span id="summary-dropoff-location"></span></p>
                                        <p><strong>Price per 30 minutes:</strong> TZS <?php echo number_format($minibus['price_per_30min']); ?></p>
                                        <p><strong>Total Duration:</strong> <span id="summary-duration">0</span> minutes</p>
                                        <p><strong>Total Price:</strong> TZS <span id="summary-total-price">0</span></p>
                                    </div>
                                </div>

                                <button type="submit" class="btn btn-primary btn-lg w-100">Confirm Booking</button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Footer -->
    <footer class="bg-dark text-light py-4">
        <div class="container">
            <div class="row">
                <div class="col-md-4">
                    <h5>Contact Us</h5>
                    <p>Phone: +255 683749514<br>
                    Email: info@safariminibus.co.tz</p>
                </div>
                <div class="col-md-4">
                    <h5>Quick Links</h5>
                    <ul class="list-unstyled">
                        <li><a href="about.php" class="text-light">About Us</a></li>
                        <li><a href="services.php" class="text-light">Our Services</a></li>
                    </ul>
                </div>
            </div>
        </div>
    </footer>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
    <script src="https://unpkg.com/leaflet-control-geocoder/dist/Control.Geocoder.js"></script>
    <script>
        // Initialize maps
        let pickupMap, dropoffMap;
        let pickupMarker, dropoffMarker;
        let pickupGeocoder, dropoffGeocoder;
        const defaultLocation = [-6.7924, 39.2083]; // Dar es Salaam coordinates

        function initMaps() {
            try {
                // Initialize pickup map
                pickupMap = L.map('pickupMap', {
                    center: defaultLocation,
                    zoom: 13,
                    zoomControl: true
                });
                
                L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                    attribution: '© OpenStreetMap contributors',
                    maxZoom: 19
                }).addTo(pickupMap);

                pickupMarker = L.marker(defaultLocation, {
                    draggable: true,
                    title: 'Pickup Location'
                }).addTo(pickupMap);

                pickupGeocoder = L.Control.geocoder({
                    defaultMarkGeocode: false,
                    placeholder: 'Search pickup location...',
                    errorMessage: 'Nothing found.',
                    class: 'custom-geocoder'
                }).addTo(pickupMap);

                // Initialize dropoff map
                dropoffMap = L.map('dropoffMap', {
                    center: defaultLocation,
                    zoom: 13,
                    zoomControl: true
                });
                
                L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                    attribution: '© OpenStreetMap contributors',
                    maxZoom: 19
                }).addTo(dropoffMap);

                dropoffMarker = L.marker(defaultLocation, {
                    draggable: true,
                    title: 'Dropoff Location'
                }).addTo(dropoffMap);

                dropoffGeocoder = L.Control.geocoder({
                    defaultMarkGeocode: false,
                    placeholder: 'Search dropoff location...',
                    errorMessage: 'Nothing found.',
                    class: 'custom-geocoder'
                }).addTo(dropoffMap);

                // Handle pickup map interactions
                pickupMap.on('click', function(e) {
                    pickupMarker.setLatLng(e.latlng);
                    updatePickupLocation(e.latlng);
                });

                pickupMarker.on('dragend', function(e) {
                    updatePickupLocation(e.target.getLatLng());
                });

                pickupGeocoder.on('markgeocode', function(e) {
                    const bbox = e.geocode.bbox;
                    const poly = L.polygon([
                        bbox.getSouthEast(),
                        bbox.getNorthEast(),
                        bbox.getNorthWest(),
                        bbox.getSouthWest()
                    ]);
                    pickupMap.fitBounds(poly.getBounds());
                    pickupMarker.setLatLng(e.geocode.center);
                    updatePickupLocation(e.geocode.center, e.geocode.name);
                });

                // Handle dropoff map interactions
                dropoffMap.on('click', function(e) {
                    dropoffMarker.setLatLng(e.latlng);
                    updateDropoffLocation(e.latlng);
                });

                dropoffMarker.on('dragend', function(e) {
                    updateDropoffLocation(e.target.getLatLng());
                });

                dropoffGeocoder.on('markgeocode', function(e) {
                    const bbox = e.geocode.bbox;
                    const poly = L.polygon([
                        bbox.getSouthEast(),
                        bbox.getNorthEast(),
                        bbox.getNorthWest(),
                        bbox.getSouthWest()
                    ]);
                    dropoffMap.fitBounds(poly.getBounds());
                    dropoffMarker.setLatLng(e.geocode.center);
                    updateDropoffLocation(e.geocode.center, e.geocode.name);
                });

                // Set initial locations
                updatePickupLocation(defaultLocation, 'Dar es Salaam, Tanzania');
                updateDropoffLocation(defaultLocation, 'Dar es Salaam, Tanzania');

                // Force map refresh after a short delay
                setTimeout(() => {
                    pickupMap.invalidateSize();
                    dropoffMap.invalidateSize();
                }, 100);

            } catch (error) {
                console.error('Error initializing maps:', error);
                document.getElementById('pickupMap').innerHTML = '<div class="alert alert-danger">Error loading pickup map. Please try again later.</div>';
                document.getElementById('dropoffMap').innerHTML = '<div class="alert alert-danger">Error loading dropoff map. Please try again later.</div>';
            }
        }

        function updatePickupLocation(latlng, address = null) {
            document.getElementById('pickup_latitude').value = latlng.lat;
            document.getElementById('pickup_longitude').value = latlng.lng;

            if (!address) {
                fetch(`https://nominatim.openstreetmap.org/reverse?format=json&lat=${latlng.lat}&lon=${latlng.lng}`)
                    .then(response => response.json())
                    .then(data => {
                        document.getElementById('pickup_location').value = data.display_name;
                    })
                    .catch(error => {
                        console.error('Error getting address:', error);
                    });
            } else {
                document.getElementById('pickup_location').value = address;
            }
        }

        function updateDropoffLocation(latlng, address = null) {
            document.getElementById('dropoff_latitude').value = latlng.lat;
            document.getElementById('dropoff_longitude').value = latlng.lng;

            if (!address) {
                fetch(`https://nominatim.openstreetmap.org/reverse?format=json&lat=${latlng.lat}&lon=${latlng.lng}`)
                    .then(response => response.json())
                    .then(data => {
                        document.getElementById('dropoff_location').value = data.display_name;
                    })
                    .catch(error => {
                        console.error('Error getting address:', error);
                    });
            } else {
                document.getElementById('dropoff_location').value = address;
            }
        }

        // Function to update available pickup times based on selected date
        function updatePickupTimes() {
            const startDate = document.getElementById('start_date').value;
            const pickupTime = document.getElementById('pickup_time');
            const now = new Date();
            const selectedDate = new Date(startDate);
            
            // Clear existing options
            pickupTime.innerHTML = '<option value="">Select Time</option>';
            
            // Check if selected date is in the past
            if (selectedDate < new Date(now.toDateString())) {
                pickupTime.innerHTML = '<option value="">No times available for past dates</option>';
                pickupTime.disabled = true;
                return;
            }
            
            // Enable the select element
            pickupTime.disabled = false;
            
            // If selected date is today
            if (selectedDate.toDateString() === now.toDateString()) {
                // Get current time rounded up to next 10 minutes
                const currentHour = now.getHours();
                const currentMinute = Math.ceil(now.getMinutes() / 10) * 10;
                
                // Add 10 minutes to current time
                let startHour = currentHour;
                let startMinute = currentMinute + 10;
                
                // Adjust if minutes exceed 60
                if (startMinute >= 60) {
                    startHour += 1;
                    startMinute -= 60;
                }
                
                // Generate time options starting from current time + 10 minutes
                for (let hour = startHour; hour < 24; hour++) {
                    const startMinuteForHour = hour === startHour ? startMinute : 0;
                    for (let minute = startMinuteForHour; minute < 60; minute += 10) {
                        const timeString = `${hour.toString().padStart(2, '0')}:${minute.toString().padStart(2, '0')}`;
                        const option = document.createElement('option');
                        option.value = timeString;
                        option.textContent = timeString;
                        pickupTime.appendChild(option);
                    }
                }
            } else {
                // For future dates, allow all times
                for (let hour = 0; hour < 24; hour++) {
                    for (let minute = 0; minute < 60; minute += 10) {
                        const timeString = `${hour.toString().padStart(2, '0')}:${minute.toString().padStart(2, '0')}`;
                        const option = document.createElement('option');
                        option.value = timeString;
                        option.textContent = timeString;
                        pickupTime.appendChild(option);
                    }
                }
            }
        }

        // Function to update available dropoff times based on selected date and pickup time
        function updateDropoffTimes() {
            const dropoffDate = document.getElementById('dropoff_date').value;
            const pickupTime = document.getElementById('pickup_time').value;
            const dropoffTime = document.getElementById('dropoff_time');
            const now = new Date();
            const selectedDate = new Date(dropoffDate);
            
            // Clear existing options
            dropoffTime.innerHTML = '<option value="">Select Time</option>';
            
            // Check if selected date is in the past
            if (selectedDate < new Date(now.toDateString())) {
                dropoffTime.innerHTML = '<option value="">No times available for past dates</option>';
                dropoffTime.disabled = true;
                return;
            }

            // If no pickup time is selected
            if (!pickupTime) {
                dropoffTime.innerHTML = '<option value="">Please select pickup time first</option>';
                dropoffTime.disabled = true;
                return;
            }
            
            // Enable the select element
            dropoffTime.disabled = false;
            
            // Parse pickup time
            const [pickupHour, pickupMinute] = pickupTime.split(':').map(Number);
            
            // Calculate start time (30 minutes after pickup)
            let startHour = pickupHour;
            let startMinute = pickupMinute + 30;
            
            // Adjust if minutes exceed 60
            if (startMinute >= 60) {
                startHour += 1;
                startMinute -= 60;
            }
            
            // If selected date is today
            if (selectedDate.toDateString() === now.toDateString()) {
                const currentHour = now.getHours();
                const currentMinute = now.getMinutes();
                
                // If calculated start time is before current time, use current time + 10 minutes
                if (startHour < currentHour || (startHour === currentHour && startMinute <= currentMinute)) {
                    startHour = currentHour;
                    startMinute = Math.ceil(currentMinute / 10) * 10 + 10;
                    
                    // Adjust if minutes exceed 60
                    if (startMinute >= 60) {
                        startHour += 1;
                        startMinute -= 60;
                    }
                }
            }
            
            // Generate time options starting from calculated start time
            for (let hour = startHour; hour < 24; hour++) {
                const startMinuteForHour = hour === startHour ? startMinute : 0;
                for (let minute = startMinuteForHour; minute < 60; minute += 10) {
                    const timeString = `${hour.toString().padStart(2, '0')}:${minute.toString().padStart(2, '0')}`;
                    const option = document.createElement('option');
                    option.value = timeString;
                    option.textContent = timeString;
                    dropoffTime.appendChild(option);
                }
            }
        }

        // Add event listeners for date and time changes
        document.getElementById('start_date').addEventListener('change', function() {
            const selectedDate = new Date(this.value);
            const today = new Date();
            
            // Check if selected date is in the past
            if (selectedDate < new Date(today.toDateString())) {
                alert('Please select a future date');
                this.value = today.toISOString().split('T')[0];
            }
            
            updatePickupTimes();
            updateDropoffTimes();
        });

        document.getElementById('pickup_time').addEventListener('change', function() {
            updateDropoffTimes();
        });

        document.getElementById('dropoff_date').addEventListener('change', function() {
            const selectedDate = new Date(this.value);
            const today = new Date();
            
            // Check if selected date is in the past
            if (selectedDate < new Date(today.toDateString())) {
                alert('Please select a future date');
                this.value = today.toISOString().split('T')[0];
            }
            
            updateDropoffTimes();
        });

        // Initialize maps and time slots when page loads
        document.addEventListener('DOMContentLoaded', function() {
            initMaps();
            updatePickupTimes();
            updateDropoffTimes();
        });

        function updateBookingSummary() {
            const pickupDate = document.getElementById('start_date').value;
            const pickupTime = document.getElementById('pickup_time').value;
            const dropoffDate = document.getElementById('dropoff_date').value;
            const dropoffTime = document.getElementById('dropoff_time').value;
            const pickupLocation = document.getElementById('pickup_location').value;
            const dropoffLocation = document.getElementById('dropoff_location').value;
            
            // Update summary fields
            document.getElementById('summary-pickup-date').textContent = pickupDate;
            document.getElementById('summary-pickup-time').textContent = pickupTime;
            document.getElementById('summary-dropoff-date').textContent = dropoffDate;
            document.getElementById('summary-dropoff-time').textContent = dropoffTime;
            document.getElementById('summary-pickup-location').textContent = pickupLocation;
            document.getElementById('summary-dropoff-location').textContent = dropoffLocation;
            
            // Calculate duration in minutes
            if (pickupDate && pickupTime && dropoffDate && dropoffTime) {
                const pickup = new Date(`${pickupDate}T${pickupTime}`);
                const dropoff = new Date(`${dropoffDate}T${dropoffTime}`);
                const durationMinutes = Math.round((dropoff - pickup) / (1000 * 60));
                
                // Calculate total price
                const pricePer30Min = <?php echo $minibus['price_per_30min']; ?>;
                const totalPrice = Math.ceil(durationMinutes / 30) * pricePer30Min;
                
                document.getElementById('summary-duration').textContent = durationMinutes;
                document.getElementById('summary-total-price').textContent = totalPrice.toLocaleString();
            }
        }

        // Add event listeners for all relevant fields
        document.getElementById('start_date').addEventListener('change', updateBookingSummary);
        document.getElementById('pickup_time').addEventListener('change', updateBookingSummary);
        document.getElementById('dropoff_date').addEventListener('change', updateBookingSummary);
        document.getElementById('dropoff_time').addEventListener('change', updateBookingSummary);
        document.getElementById('pickup_location').addEventListener('change', updateBookingSummary);
        document.getElementById('dropoff_location').addEventListener('change', updateBookingSummary);

        // Initial update
        updateBookingSummary();
    </script>
</body>
</html> 