<?php
/**
 * Main Index - Router
 */

require_once __DIR__ . '/config/config.php';

// Simple router
$request_uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
// Collapse accidental double slashes (e.g. from a trailing slash in APP_URL)
$request_uri = preg_replace('#/+#', '/', $request_uri);
$request_method = $_SERVER['REQUEST_METHOD'];

// Reject path traversal attempts before they're used to build filesystem paths
if (strpos($request_uri, '..') !== false) {
    http_response_code(400);
    echo "Bad request";
    exit;
}

// Clean URL -> physical view file, plus who is allowed to load it.
// 'auth' => must be logged in. 'allow' => only these roles may view it (others get
// bounced to their own landing page); omitted means any authenticated role is fine.
$viewRoutes = [
    '/login'                  => ['file' => 'views/login.html', 'guest' => true],
    '/activate'                => ['file' => 'views/activate.html', 'auth' => true],
    '/reset-password'          => ['file' => 'views/reset_password.html', 'auth' => true],
    '/pending-approval'        => ['file' => 'views/pending_approval.html', 'auth' => true],
    '/confirm-device-change'   => ['file' => 'views/confirm_device_change.html'],
    '/dashboard'               => ['file' => 'views/dashboard.html', 'auth' => true, 'allow' => ['employee', 'manager']],
    '/new-request'             => ['file' => 'views/new_request.html', 'auth' => true, 'allow' => ['employee', 'manager']],
    '/my-requests'             => ['file' => 'views/my_requests.html', 'auth' => true, 'allow' => ['employee', 'manager']],
    '/team-requests'           => ['file' => 'views/team_leave_requests.html', 'auth' => true, 'allow' => ['manager']],
    '/device-requests'         => ['file' => 'views/manager_device_requests.html', 'auth' => true, 'allow' => ['manager']],
    '/my-info'                 => ['file' => 'views/my_info.html', 'auth' => true],
    '/settings'                => ['file' => 'views/settings.html', 'auth' => true],
    '/admin'                   => ['file' => 'views/admin.html', 'auth' => true, 'allow' => ['admin']],
    '/admin/leave-requests'    => ['file' => 'views/admin_leave_requests.html', 'auth' => true, 'allow' => ['admin']],
    '/admin/policies'          => ['file' => 'views/admin_policies.html', 'auth' => true, 'allow' => ['admin']],
    '/admin/integrations'      => ['file' => 'views/admin_hris_clients.html', 'auth' => true, 'allow' => ['admin']],
    '/admin/create-employee'   => ['file' => 'views/admin_create_employee.html', 'auth' => true, 'allow' => ['admin']],
    '/admin/manage-users'      => ['file' => 'views/admin_manage_users.html', 'auth' => true, 'allow' => ['admin']],
    '/admin/device-requests'   => ['file' => 'views/admin_device_requests.html', 'auth' => true, 'allow' => ['admin']],
    '/hr'                      => ['file' => 'views/hr.html', 'auth' => true, 'allow' => ['hr']],
    '/hr/leave-requests'       => ['file' => 'views/hr_leave_requests.html', 'auth' => true, 'allow' => ['hr']],
    '/hr/employees'            => ['file' => 'views/hr_employees.html', 'auth' => true, 'allow' => ['hr']],
    '/hr/device-requests'      => ['file' => 'views/hr_device_requests.html', 'auth' => true, 'allow' => ['hr']],
];

// Where each role lands after login / when bounced off a page it can't access
$roleLandingPage = [
    'admin' => '/admin',
    'hr' => '/hr',
    'manager' => '/dashboard',
    'employee' => '/dashboard',
];

// API routes
if (strpos($request_uri, '/api/') === 0) {
    $api_file = __DIR__ . $request_uri;
    if (pathinfo($api_file, PATHINFO_EXTENSION) === 'php' && file_exists($api_file)) {
        require_once $api_file;
    } else {
        http_response_code(404);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'API endpoint not found']);
    }
}
// View routes (checked before generic static handling since these live outside public/)
elseif (array_key_exists($request_uri, $viewRoutes)) {
    $route = $viewRoutes[$request_uri];

    if (!empty($route['auth']) || !empty($route['guest'])) {
        require_once __DIR__ . '/src/database/Database.php';
        require_once __DIR__ . '/src/auth/Auth.php';

        $isAuthenticated = Auth::isAuthenticated();
        $currentUser = $isAuthenticated ? Auth::getCurrentUser() : null;
        $landingPage = $currentUser ? ($roleLandingPage[$currentUser['role']] ?? '/dashboard') : '/dashboard';

        if (!empty($route['guest']) && $isAuthenticated) {
            header('Location: ' . $landingPage);
            exit;
        }

        if (!empty($route['auth'])) {
            if (!$isAuthenticated) {
                header('Location: /login');
                exit;
            }

            // Activation must be completed (and, after that, approved by an admin)
            // before any page other than /activate, /reset-password, or /pending-approval can be reached.
            $activated = !empty($currentUser['password_set']);
            $approved = !empty($currentUser['is_active']);
            
            // Check if user is in password reset flow
            $db = Database::getInstance();
            $isPasswordResetFlow = (bool) $db->getRow(
                "SELECT id FROM audit_log WHERE user_id = ? AND action = 'password_reset_requested' LIMIT 1",
                [$currentUser['id']]
            );

            if ($request_uri === '/reset-password') {
                // Password reset page: only for users with pending password reset
                if (!$isPasswordResetFlow || $activated) {
                    header('Location: ' . $landingPage);
                    exit;
                }
            } elseif ($request_uri === '/activate') {
                // Activation page: only for new accounts, not password resets
                if ($isPasswordResetFlow || $activated) {
                    header('Location: ' . ($isPasswordResetFlow ? '/reset-password' : ($approved ? $landingPage : '/pending-approval')));
                    exit;
                }
            } elseif ($request_uri === '/pending-approval') {
                if (!$activated) {
                    header('Location: ' . ($isPasswordResetFlow ? '/reset-password' : '/activate'));
                    exit;
                }
                if ($approved) {
                    header('Location: ' . $landingPage);
                    exit;
                }
            } else {
                if (!$activated) {
                    header('Location: ' . ($isPasswordResetFlow ? '/reset-password' : '/activate'));
                    exit;
                }
                if (!$approved) {
                    header('Location: /pending-approval');
                    exit;
                }
            }

            if (!empty($route['allow']) && !in_array($currentUser['role'], $route['allow'], true)) {
                header('Location: ' . $landingPage);
                exit;
            }
        }
    }

    $file_path = __DIR__ . '/' . $route['file'];
    if (file_exists($file_path)) {
        header('Content-Type: text/html');
        readfile($file_path);
    } else {
        http_response_code(404);
        echo "Page not found";
    }
}
// Static files
elseif (in_array(pathinfo($request_uri, PATHINFO_EXTENSION), ['css', 'js', 'html', 'png', 'jpg', 'jpeg', 'gif', 'svg', 'ico'])) {
    $file_path = __DIR__ . '/public' . $request_uri;
    if (file_exists($file_path)) {
        $mime_types = [
            'css' => 'text/css',
            'js' => 'application/javascript',
            'html' => 'text/html',
            'png' => 'image/png',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'svg' => 'image/svg+xml',
            'ico' => 'image/x-icon'
        ];
        $ext = pathinfo($file_path, PATHINFO_EXTENSION);
        header('Content-Type: ' . ($mime_types[$ext] ?? 'application/octet-stream'));
        readfile($file_path);
    } else {
        http_response_code(404);
        echo "File not found";
    }
}
// Default to the dashboard; the route above redirects unauthenticated
// visitors to /login and admins to /admin
else {
    header('Location: /dashboard');
    exit;
}
?>
