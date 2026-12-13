<?php
session_start();
require_once '../config/database.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: ../auth/login.php');
    exit;
}

$user_id = (int)$_SESSION['user_id'];
$role = $_SESSION['user_role'] ?? 'student';
$attachment_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($attachment_id <= 0) {
    http_response_code(400);
    echo 'Invalid attachment ID.';
    exit;
}

$stmt = $pdo->prepare('
    SELECT la.*, l.subject_id, s.instructor_id
    FROM lesson_attachments la
    JOIN lessons l ON l.id = la.lesson_id
    JOIN subjects s ON s.id = l.subject_id
    WHERE la.id = ?
');
$stmt->execute([$attachment_id]);
$attachment = $stmt->fetch();

if (!$attachment) {
    http_response_code(404);
    echo 'Attachment not found.';
    exit;
}

if ($role === 'student') {
    $enrollmentCheck = $pdo->prepare('SELECT id FROM enrollments WHERE student_id = ? AND subject_id = ?');
    $enrollmentCheck->execute([$user_id, $attachment['subject_id']]);
    if (!$enrollmentCheck->fetch()) {
        http_response_code(403);
        echo 'You do not have access to this lesson attachment.';
        exit;
    }
} elseif ($role === 'instructor' && (int)$attachment['instructor_id'] !== (int)$user_id) {
    http_response_code(403);
    echo 'You do not have access to this lesson attachment.';
    exit;
} elseif ($role !== 'admin' && $role !== 'instructor') {
    http_response_code(403);
    echo 'You do not have access to this lesson attachment.';
    exit;
}

$storedName = basename(str_replace('\\', '/', $attachment['file_path']));
$file_path = dirname(__DIR__) . '/uploads/lessons/' . $storedName;
if (!is_file($file_path) || !is_readable($file_path)) {
    http_response_code(404);
    echo 'File not found.';
    exit;
}

$extension = strtolower(pathinfo($attachment['file_name'], PATHINFO_EXTENSION));
$mime_types = [
    'pdf' => 'application/pdf',
    'doc' => 'application/msword',
    'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'ppt' => 'application/vnd.ms-powerpoint',
    'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
    'xls' => 'application/vnd.ms-excel',
    'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    'png' => 'image/png',
    'jpg' => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'gif' => 'image/gif',
    'webp' => 'image/webp',
    'mp4' => 'video/mp4',
    'webm' => 'video/webm',
    'mp3' => 'audio/mpeg',
    'wav' => 'audio/wav',
    'txt' => 'text/plain',
    'csv' => 'text/csv',
];

$mime_type = $mime_types[$extension] ?? 'application/octet-stream';
$disposition = isset($_GET['download']) ? 'attachment' : 'inline';
$safe_name = basename(str_replace(["\r", "\n"], '', $attachment['file_name']));

header('Content-Type: ' . $mime_type);
header('X-Content-Type-Options: nosniff');
header("Content-Disposition: " . $disposition . "; filename=\"download\"; filename*=UTF-8''" . rawurlencode($safe_name));
header('Content-Length: ' . filesize($file_path));
readfile($file_path);
exit;
