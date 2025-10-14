<?php
include 'config.php';

// Redirect if not logged in or invalid user_id
if (!isset($_SESSION['user_id']) || !is_numeric($_SESSION['user_id'])) {
    header("Location: login.php");
    exit();
}

// Verify user exists in database
$user_id = $_SESSION['user_id'];
$stmt = $conn->prepare("SELECT id FROM users WHERE id = ?");
$stmt->bind_param("i", $user_id);
$stmt->execute();
if (!$stmt->get_result()->fetch_assoc()) {
    session_destroy();
    header("Location: login.php?error=invalid_user");
    exit();
}
$stmt->close();

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action'])) {
    // Post new complaint (students only)
    if ($_POST['action'] == 'post' && $_SESSION['role'] == 'student') {
        $title = $_POST['title'] ?? '';
        $content = $_POST['content'] ?? '';
        $department = $_POST['department'] ?? NULL;
        $media_path = NULL;

        if (empty($title) || empty($content)) {
            $response = ['success' => false, 'message' => 'Title and content are required.'];
        } else {
            // Handle file upload
            if (isset($_FILES['media']) && $_FILES['media']['error'] === 0) {
                $file = $_FILES['media'];
                $allowed_types = ['image/jpeg', 'image/png', 'video/mp4'];
                $max_size = $file['type'] === 'video/mp4' ? 50 * 1024 * 1024 : 5 * 1024 * 1024;
                $file_ext = pathinfo($file['name'], PATHINFO_EXTENSION);
                $new_name = uniqid() . '.' . $file_ext;
                $upload_path = 'uploads/' . $new_name;

                if (!in_array($file['type'], $allowed_types)) {
                    $response = ['success' => false, 'message' => 'Invalid file type. Use JPG, PNG, or MP4.'];
                } elseif ($file['size'] > $max_size) {
                    $response = ['success' => false, 'message' => 'File too large. Images ≤5MB, Videos ≤50MB.'];
                } elseif (!move_uploaded_file($file['tmp_name'], $upload_path)) {
                    $response = ['success' => false, 'message' => 'File upload failed. Check uploads/ folder permissions.'];
                } else {
                    $media_path = $upload_path;
                }
            }

            if (!isset($response)) {
                $stmt = $conn->prepare("INSERT INTO complaints (user_id, title, content, department, media_path) VALUES (?, ?, ?, ?, ?)");
                $stmt->bind_param("issss", $user_id, $title, $content, $department, $media_path);
                if ($stmt->execute()) { // Line 47
                    $new_post_id = $stmt->insert_id;
                    $stmt->close();

                    $stmt = $conn->prepare("SELECT username, image FROM users WHERE id = ?");
                    $stmt->bind_param("i", $user_id);
                    $stmt->execute();
                    $user = $stmt->get_result()->fetch_assoc();
                    $stmt->close();

                    $response = [
                        'success' => true,
                        'message' => 'Complaint posted successfully!',
                        'post' => [
                            'id' => $new_post_id,
                            'title' => htmlspecialchars($title),
                            'content' => htmlspecialchars($content),
                            'username' => htmlspecialchars($user['username']),
                            'image' => $user['image'] ?? 'default-profile.png',
                            'department' => htmlspecialchars($department ?? ''),
                            'media_path' => $media_path ? htmlspecialchars($media_path) : ''
                        ]
                    ];
                } else {
                    $response = ['success' => false, 'message' => 'Database error: ' . $conn->error];
                }
            }
        }
    }

    // Like a post
    if ($_POST['action'] == 'like') {
        $post_id = $_POST['post_id'] ?? 0;
        $stmt = $conn->prepare("SELECT id FROM likes WHERE user_id = ? AND post_id = ?");
        $stmt->bind_param("ii", $user_id, $post_id);
        $stmt->execute();
        $existing_like = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($existing_like) {
            $stmt = $conn->prepare("DELETE FROM likes WHERE user_id = ? AND post_id = ?");
            $stmt->bind_param("ii", $user_id, $post_id);
            $stmt->execute();
            $stmt->close();
            $response = ['success' => true, 'liked' => false];
        } else {
            $stmt = $conn->prepare("INSERT INTO likes (user_id, post_id) VALUES (?, ?)");
            $stmt->bind_param("ii", $user_id, $post_id);
            $stmt->execute();
            $stmt->close();
            $response = ['success' => true, 'liked' => true];
        }
    }

    // Repost a complaint
    if ($_POST['action'] == 'repost' && $_SESSION['role'] == 'student') {
        $post_id = $_POST['post_id'] ?? 0;
        $stmt = $conn->prepare("SELECT * FROM complaints WHERE id = ?");
        $stmt->bind_param("i", $post_id);
        $stmt->execute();
        $original_post = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($original_post) {
            $stmt = $conn->prepare("INSERT INTO complaints (user_id, title, content, department, media_path) VALUES (?, ?, ?, ?, ?)");
            $stmt->bind_param("issss", $user_id, $original_post['title'], $original_post['content'], $original_post['department'], $original_post['media_path']);
            if ($stmt->execute()) {
                $new_post_id = $stmt->insert_id;
                $stmt->close();

                $stmt = $conn->prepare("SELECT username, image FROM users WHERE id = ?");
                $stmt->bind_param("i", $user_id);
                $stmt->execute();
                $user = $stmt->get_result()->fetch_assoc();
                $stmt->close();

                $response = [
                    'success' => true,
                    'message' => 'Repost successful!',
                    'post' => [
                        'id' => $new_post_id,
                        'title' => htmlspecialchars($original_post['title']),
                        'content' => htmlspecialchars($original_post['content']),
                        'username' => htmlspecialchars($user['username']),
                        'image' => $user['image'] ?? 'default-profile.png',
                        'department' => htmlspecialchars($original_post['department'] ?? ''),
                        'media_path' => $original_post['media_path'] ? htmlspecialchars($original_post['media_path']) : ''
                    ]
                ];
            } else {
                $response = ['success' => false, 'message' => 'Database error: ' . $conn->error];
            }
        } else {
            $response = ['success' => false, 'message' => 'Original post not found.'];
        }
    }

    // Post a comment
    if ($_POST['action'] == 'comment') {
        $post_id = $_POST['post_id'] ?? 0;
        $content = $_POST['content'] ?? '';
        if (empty($content)) {
            $response = ['success' => false, 'message' => 'Comment content is required.'];
        } else {
            $stmt = $conn->prepare("INSERT INTO comments (post_id, user_id, content) VALUES (?, ?, ?)");
            $stmt->bind_param("iis", $post_id, $user_id, $content);
            if ($stmt->execute()) {
                $comment_id = $stmt->insert_id;
                $stmt->close();

                $stmt = $conn->prepare("SELECT username, image FROM users WHERE id = ?");
                $stmt->bind_param("i", $user_id);
                $stmt->execute();
                $user = $stmt->get_result()->fetch_assoc();
                $stmt->close();

                $response = [
                    'success' => true,
                    'message' => 'Comment posted successfully!',
                    'comment' => [
                        'id' => $comment_id,
                        'content' => htmlspecialchars($content),
                        'username' => htmlspecialchars($user['username']),
                        'image' => $user['image'] ?? 'default-profile.png'
                    ]
                ];
            } else {
                $response = ['success' => false, 'message' => 'Database error: ' . $conn->error];
            }
        }
    }

    if (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && $_SERVER['HTTP_X_REQUESTED_WITH'] === 'XMLHttpRequest') {
        header('Content-Type: application/json');
        echo json_encode($response);
        exit();
    } else {
        header("Location: dashboard.php");
        exit();
    }
}

// Fetch complaints with like and comment counts
$department_filter = $_GET['department'] ?? '';
$sql = "SELECT c.*, u.username, u.image, 
        COALESCE(like_counts.like_count, 0) as like_count,
        COALESCE(comment_counts.comment_count, 0) as comment_count
        FROM complaints c 
        JOIN users u ON c.user_id = u.id
        LEFT JOIN (SELECT post_id, COUNT(*) as like_count FROM likes GROUP BY post_id) like_counts ON c.id = like_counts.post_id
        LEFT JOIN (SELECT post_id, COUNT(*) as comment_count FROM comments GROUP BY post_id) comment_counts ON c.id = comment_counts.post_id";
if ($department_filter) {
    $sql .= " WHERE c.department = ?";
}
$sql .= " ORDER BY c.created_at DESC";
if ($department_filter) {
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("s", $department_filter);
    $stmt->execute();
    $complaints = $stmt->get_result();
} else {
    $complaints = $conn->query($sql);
}

// Fetch comments for each post
$comments_by_post = [];
$comment_sql = "SELECT cm.*, u.username, u.image FROM comments cm JOIN users u ON cm.user_id = u.id ORDER BY cm.created_at DESC";
$comment_result = $conn->query($comment_sql);
while ($comment = $comment_result->fetch_assoc()) {
    $comments_by_post[$comment['post_id']][] = $comment;
}

$departments = ['Cafeteria', 'Library', 'Hostel', 'IT Services', 'Academic Office'];
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard - <?php echo $_SESSION['username']; ?> (<?php echo $_SESSION['role']; ?>)</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="style.css">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/emoji-mart@latest/css/emoji-mart.css">
</head>
<body class="dark-mode">
    <div class="d-flex">
        <!-- Left Sidebar -->
        <aside class="left-sidebar sidebar p-4">
            <div class="logo mb-4">
                <h3 class="text-white fw-bold">Bugema Complaints</h3>
            </div>
            <nav class="nav flex-column gap-3">
                <a href="dashboard.php" class="nav-link d-flex align-items-center gap-2 <?php echo !$department_filter ? 'active' : ''; ?>">
                    <i class="bi bi-house fs-3"></i><span>Home</span>
                </a>
                <a href="#" class="nav-link d-flex align-items-center gap-2">
                    <i class="bi bi-search fs-3"></i><span>Explore</span>
                </a>
                <a href="#" class="nav-link d-flex align-items-center gap-2">
                    <i class="bi bi-bell fs-3"></i><span>Notifications</span>
                </a>
                <a href="#" class="nav-link d-flex align-items-center gap-2" data-bs-toggle="modal" data-bs-target="#departmentsModal">
                    <i class="bi bi-building fs-3"></i><span>Departments</span>
                </a>
                <?php if ($_SESSION['role'] == 'student'): ?>
                    <button class="nav-link btn btn-primary mt-2 post-button d-flex align-items-center gap-2" data-bs-toggle="modal" data-bs-target="#postModal">
                        <i class="bi bi-pencil-square fs-3"></i><span>Post</span>
                    </button>
                <?php endif; ?>
                <a href="#" class="nav-link d-flex align-items-center gap-2 mt-auto profile-link">
                    <img src="assets/<?php echo $_SESSION['image'] ?? 'default-profile.png'; ?>" alt="Profile" class="profile-pic rounded-circle">
                    <span><?php echo $_SESSION['username']; ?></span>
                </a>
            </nav>
            <div class="modal fade" id="departmentsModal" tabindex="-1" aria-hidden="true">
                <div class="modal-dialog modal-sm">
                    <div class="modal-content">
                        <div class="modal-header">
                            <h5 class="modal-title">Filter by Department</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">
                            <a href="dashboard.php" class="d-block mb-2 <?php echo !$department_filter ? 'text-primary' : ''; ?>">All Departments</a>
                            <?php foreach ($departments as $dept): ?>
                                <a href="dashboard.php?department=<?php echo urlencode($dept); ?>" class="d-block mb-2 <?php echo $department_filter === $dept ? 'text-primary' : ''; ?>">
                                    <?php echo htmlspecialchars($dept); ?>
                                </a>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            </div>
        </aside>

        <!-- Main Content -->
        <main class="feed flex-grow-1 p-3">
            <header class="d-flex justify-content-between align-items-center mb-3">
                <h1>Complaint Feed <?php echo $department_filter ? "($department_filter)" : ''; ?></h1>
                <button id="theme-toggle" class="btn btn-primary">Switch to Light Mode</button>
            </header>
            <?php if ($complaints->num_rows === 0): ?>
                <p>No complaints found<?php echo $department_filter ? " for $department_filter" : ''; ?>.</p>
            <?php else: ?>
                <?php while ($complaint = $complaints->fetch_assoc()): ?>
                <div class="post card mb-3" data-post-id="<?php echo $complaint['id']; ?>">
                    <div class="card-body">
                        <div class="post-header d-flex gap-2 align-items-center">
                            <img src="assets/<?php echo $complaint['image'] ?? 'default-profile.png'; ?>" alt="User" class="profile-pic rounded-circle">
                            <span class="username"><?php echo htmlspecialchars($complaint['username']); ?></span>
                            <span class="timestamp text-muted"><?php echo $complaint['created_at']; ?></span>
                            <span class="status badge <?php echo $complaint['status'] == 'open' ? 'bg-warning' : ($complaint['status'] == 'in_progress' ? 'bg-info' : 'bg-success'); ?>">
                                <?php echo $complaint['status']; ?>
                            </span>
                            <?php if ($complaint['department']): ?>
                                <span class="department badge bg-secondary"><?php echo htmlspecialchars($complaint['department']); ?></span>
                            <?php endif; ?>
                        </div>
                        <h3 class="card-title mt-2"><?php echo htmlspecialchars($complaint['title']); ?></h3>
                        <p class="card-text"><?php echo htmlspecialchars($complaint['content']); ?></p>
                        <?php if ($complaint['media_path']): ?>
                            <?php if (strpos($complaint['media_path'], '.mp4') !== false): ?>
                                <video controls class="w-100 rounded" style="max-height: 200px;">
                                    <source src="<?php echo htmlspecialchars($complaint['media_path']); ?>" type="video/mp4">
                                </video>
                            <?php else: ?>
                                <img src="<?php echo htmlspecialchars($complaint['media_path']); ?>" alt="Media" class="w-100 rounded" style="max-height: 200px;">
                            <?php endif; ?>
                        <?php endif; ?>
                        <div class="post-actions d-flex gap-3 mt-2">
                            <button class="btn btn-sm btn-outline-primary like-btn" data-post-id="<?php echo $complaint['id']; ?>">
                                <i class="bi bi-heart"></i> Like (<span class="like-count"><?php echo $complaint['like_count']; ?></span>)
                            </button>
                            <button class="btn btn-sm btn-outline-primary share-btn" data-post-id="<?php echo $complaint['id']; ?>">
                                <i class="bi bi-share"></i> Share
                            </button>
                            <button class="btn btn-sm btn-outline-primary repost-btn" data-post-id="<?php echo $complaint['id']; ?>">
                                <i class="bi bi-repeat"></i> Repost
                            </button>
                            <button class="btn btn-sm btn-outline-primary comment-btn" data-bs-toggle="collapse" data-bs-target="#comments-<?php echo $complaint['id']; ?>">
                                <i class="bi bi-chat"></i> Comment (<span class="comment-count"><?php echo $complaint['comment_count']; ?></span>)
                            </button>
                        </div>
                        <div class="collapse" id="comments-<?php echo $complaint['id']; ?>">
                            <div class="comments-list mt-2">
                                <?php if (isset($comments_by_post[$complaint['id']])): ?>
                                    <?php foreach ($comments_by_post[$complaint['id']] as $comment): ?>
                                        <div class="comment card mb-2">
                                            <div class="card-body">
                                                <div class="d-flex gap-2 align-items-center">
                                                    <img src="assets/<?php echo $comment['image'] ?? 'default-profile.png'; ?>" alt="User" class="profile-pic rounded-circle" style="width: 32px; height: 32px;">
                                                    <span class="username"><?php echo htmlspecialchars($comment['username']); ?></span>
                                                    <span class="timestamp text-muted"><?php echo $comment['created_at']; ?></span>
                                                </div>
                                                <p class="card-text mt-1"><?php echo htmlspecialchars($comment['content']); ?></p>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </div>
                            <form class="comment-form mt-2" data-post-id="<?php echo $complaint['id']; ?>">
                                <input type="hidden" name="action" value="comment">
                                <input type="hidden" name="post_id" value="<?php echo $complaint['id']; ?>">
                                <textarea name="content" class="form-control mb-2" placeholder="Add a comment..." required></textarea>
                                <button type="submit" class="btn btn-sm btn-primary">Post Comment</button>
                            </form>
                        </div>
                        <div class="x-post mt-2">
                            </p>
                        </div>
                    </div>
                </div>
                <?php endwhile; ?>
            <?php endif; ?>
        </main>

        <!-- Right Sidebar -->
        <aside class="right-sidebar sidebar p-3">
            <div class="live-section mb-4">
                <h3>Live on Bugema Students Complaint Center</h3>
                <p>Stay updated with the latest complaints and resolutions.</p>
            </div>
            <div class="trending-section">
                <h3>What's Happening</h3>
                <ul class="list-unstyled">
                    <li class="mb-2">Library Wi-Fi issues reported</li>
                    <li class="mb-2">Cafeteria menu feedback trending</li>
                    <li>Campus security updates</li>
                </ul>
            </div>
        </aside>

        <!-- Post Modal -->
        <?php if ($_SESSION['role'] == 'student'): ?>
        <div class="modal fade" id="postModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title">New Complaint</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <form id="post-form" method="POST" enctype="multipart/form-data">
                            <input type="hidden" name="action" value="post">
                            <div class="mb-3">
                                <input type="text" name="title" class="form-control" placeholder="Complaint Title (e.g., Cafeteria Issue)" required>
                            </div>
                            <div class="mb-3">
                                <textarea name="content" id="content-textarea" class="form-control" placeholder="Describe your complaint..." rows="4" required></textarea>
                                <div class="d-flex gap-2 mt-2">
                                    <button type="button" id="emoji-btn" class="btn btn-sm btn-outline-secondary">😊 Emoji</button>
                                    <button type="button" id="gif-btn" class="btn btn-sm btn-outline-secondary">🎥 GIF</button>
                                </div>
                            </div>
                            <div class="mb-3">
                                <select name="department" class="form-select">
                                    <option value="">Select Department (optional)</option>
                                    <?php foreach ($departments as $dept): ?>
                                        <option value="<?php echo htmlspecialchars($dept); ?>"><?php echo htmlspecialchars($dept); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="mb-3">
                                <label for="media" class="form-label">Add Photo or Video (Optional)</label>
                                <input type="file" name="media" id="media" class="form-control" accept="image/jpeg,image/png,video/mp4">
                            </div>
                            <button type="submit" class="btn btn-primary w-100">Post Complaint</button>
                        </form>
                        <div id="post-error" class="text-danger mt-2" style="display: none;"></div>
                    </div>
                </div>
            </div>
        </div>
        <?php endif; ?>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/emoji-mart@latest/dist/browser.js"></script>
    <script src="https://platform.twitter.com/widgets.js" async></script>
    <script src="script.js" defer></script>
</body>
</html>