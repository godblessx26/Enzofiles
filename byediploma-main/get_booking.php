<?php
session_start();
require_once 'config/database.php';

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'Please log in to view booking details']);
    exit();
}

if (!isset($_GET['id'])) {
    echo json_encode(['success' => false, 'message' => 'Booking ID is required']);
    exit();
}

try {
    $booking_id = (int)$_GET['id'];
    
    $stmt = $pdo->prepare("
        SELECT b.*, 
               m.name as minibus_name,
               d.name as driver_name,
               d.phone as driver_phone
        FROM bookings b
        LEFT JOIN minibuses m ON b.minibus_id = m.id
        LEFT JOIN drivers d ON b.driver_id = d.id
        WHERE b.id = ? AND b.user_id = ?
    ");
    
    $stmt->execute([$booking_id, $_SESSION['user_id']]);
    $booking = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if ($booking) {
        echo json_encode([
            'success' => true,
            'booking' => $booking
        ]);
    } else {
        echo json_encode([
            'success' => false,
            'message' => 'Booking not found'
        ]);
    }
} catch (Exception $e) {
    echo json_encode([
        'success' => false,
        'message' => 'An error occurred while fetching booking details'
    ]);
} 