<?php
session_start();
require_once '../config/database.php';
require_once __DIR__ . '/upload_helpers.php';

if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'instructor' && $_SESSION['user_role'] !== 'admin') {
    header("Location: ../auth/login.php");
    exit;
}

$user_id = $_SESSION['user_id'];
$role = $_SESSION['user_role'];
$error = '';

// Handle lesson creation
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_lesson'])) {
    $title = trim($_POST['title']);
    $topic = !empty(trim($_POST['topic'] ?? '')) ? trim($_POST['topic']) : NULL;
    $content = $_POST['content'];
    $subject_id = $_POST['subject_id'];
    $video_url = $_POST['video_url'] ?? NULL;
    try {
        $file_paths = storeLessonUploads($_FILES['lesson_files'] ?? []);
    } catch (RuntimeException $e) {
        $error = $e->getMessage();
    }

    if (!$error) {
        try {
            $pdo->beginTransaction();
            // Insert lesson
            $stmt = $pdo->prepare("INSERT INTO lessons (subject_id, title, topic, content, video_url) VALUES (?, ?, ?, ?, ?)");
            $stmt->execute([$subject_id, $title, $topic, $content, $video_url]);
            $lesson_id = $pdo->lastInsertId();

            // Insert file attachments
            if (!empty($file_paths)) {
                $stmt = $pdo->prepare("INSERT INTO lesson_attachments (lesson_id, file_name, file_path, file_size, file_type) VALUES (?, ?, ?, ?, ?)");
                foreach ($file_paths as $file) {
                    $stmt->execute([$lesson_id, $file['original_name'], $file['path'], $file['size'], $file['type']]);
                }
            }

            $pdo->commit();
            header("Location: index.php");
            exit;
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            foreach ($file_paths as $file) {
                if (is_file(dirname(__DIR__) . '/' . $file['path']) && !unlink(dirname(__DIR__) . '/' . $file['path'])) {
                    error_log('Unable to remove lesson upload after database failure: ' . $file['path']);
                }
            }
            $error = 'Error creating lesson: ' . $e->getMessage();
        }
    }
}

// Get preselected subject id
$preselected_subject_id = (int)($_GET['subject_id'] ?? $_POST['subject_id'] ?? 0);

// Get instructor's subjects
if ($role === 'instructor') {
    $stmt = $pdo->prepare("SELECT id, title FROM subjects WHERE instructor_id = ? ORDER BY title");
    $stmt->execute([$user_id]);
} else {
    $stmt = $pdo->query("SELECT id, title FROM subjects ORDER BY title");
}
$subjects = $stmt->fetchAll();

// Get existing topics for datalist suggestions
$existing_topics = $pdo->query("SELECT DISTINCT topic FROM lessons WHERE topic IS NOT NULL AND topic != '' ORDER BY topic ASC")->fetchAll();

include '../includes/header.php';
include '../includes/sidebar.php';
?>

<main class="col-md-9 ms-sm-auto col-lg-10 px-md-4 pt-4">
    <div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3" style="border-bottom: 2px solid #2563eb;">
        <h1 class="h2" style="color: #1e3a8a;">Create New Lesson</h1>
    </div>

    <div class="row">
        <div class="col-lg-8">
            <div class="card shadow border-0">
                <div class="card-header card-header-custom">
                    <h5 class="card-title mb-0">Lesson Details</h5>
                </div>
                <div class="card-body">
                    <?php if ($error): ?>
                        <div class="alert alert-danger alert-dismissible fade show" role="alert">
                            <?php echo htmlspecialchars($error); ?>
                            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                        </div>
                    <?php endif; ?>
                    <form method="POST" enctype="multipart/form-data">
                        <div class="mb-3">
                            <label class="form-label" style="color: #1e3a8a;">Select Subject</label>
                            <select name="subject_id" class="form-select" required style="border-color: #2563eb;">
                                <option value="">Choose a subject...</option>
                                <?php foreach ($subjects as $subject): ?>
                                    <option value="<?php echo $subject['id']; ?>" <?php echo $preselected_subject_id === (int)$subject['id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($subject['title']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label class="form-label" style="color: #1e3a8a;">Lesson Title</label>
                            <input type="text" name="title" class="form-control" placeholder="e.g. Introduction to HTML Elements" required style="border-color: #2563eb;">
                        </div>
                        <div class="mb-3">
                            <label class="form-label" style="color: #1e3a8a;"><i class="fas fa-folder me-1" style="color: #2563eb;"></i> Topic (Optional)</label>
                            <input type="text" name="topic" list="existingTopics" class="form-control" placeholder="e.g. Module 1: Web Development Fundamentals" style="border-color: #2563eb;">
                            <datalist id="existingTopics">
                                <?php foreach ($existing_topics as $t): ?>
                                    <option value="<?php echo htmlspecialchars($t['topic']); ?>"></option>
                                <?php endforeach; ?>
                            </datalist>
                            <div class="form-text">Type a new topic or select an existing topic to group related lessons.</div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label" style="color: #1e3a8a;">Content</label>
                            <textarea name="content" class="form-control" rows="8" required style="border-color: #2563eb;"></textarea>
                        </div>
                        <div class="mb-3">
                            <label class="form-label" style="color: #1e3a8a;">Video URL (Optional)</label>
                            <input type="url" name="video_url" class="form-control" placeholder="https://youtu.be/..." style="border-color: #2563eb;">
                        </div>
                        <div class="mb-3">
                            <label class="form-label" style="color: #1e3a8a;">Upload Files (Optional)</label>
                            <input type="file" name="lesson_files[]" class="form-control" multiple style="border-color: #2563eb;">
                            <div class="form-text">Any file format is accepted. Max size per file: 50MB. You can select multiple files.</div>
                        </div>
                        <div class="d-flex gap-2">
                            <button type="submit" name="create_lesson" class="btn" style="background: linear-gradient(135deg, #fbbf24 0%, #f59e0b 100%); color: #1e3a8a; border: none; font-weight: 600;">Create Lesson</button>
                            <a href="index.php" class="btn btn-secondary">Cancel</a>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</main>

<?php include '../includes/footer.php'; ?>
