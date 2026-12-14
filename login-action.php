<?php
// Start PHP session to manage user authentication state
// This allows storing user information after successful login
session_start();

// Include database connection file to access PDO object for user authentication
require_once 'config/database.php';
require_once 'includes/store.php'; // store_take_pending_cart(), store_safe_return()
require_once 'includes/activity.php'; // activity_log() for admin sign-ins and failed sign-ins

// Login attempt limit (stops password guessing).
// Every wrong password is already saved in activity_log as 'auth.login_failed', with the name that
// was typed and the IP address. If, in the last 15 minutes, one account name has 5 failures, or one
// IP address has 20, sign-in is paused for that name / address until the oldest failure is
// 15 minutes old. Returns how many minutes to wait, or 0 when sign-in is allowed.
// If the activity_log table is missing (old database), it never blocks anyone.
define('LOGIN_WINDOW_MIN', 15);
define('LOGIN_MAX_PER_NAME', 5);
define('LOGIN_MAX_PER_IP', 20);

function login_wait_minutes(PDO $pdo, $typed_name)
{
    $name = mb_substr((string) $typed_name, 0, 60);
    $ip = isset($_SERVER['REMOTE_ADDR']) ? substr((string) $_SERVER['REMOTE_ADDR'], 0, 45) : '';
    $wait = 0;
    try {
        foreach ([['actor_name', $name, LOGIN_MAX_PER_NAME], ['ip', $ip, LOGIN_MAX_PER_IP]] as $rule) {
            list($column, $value, $max) = $rule;
            if ($value === '') {
                continue;
            }
            // $column is one of two fixed names above, never user input
            $stmt = $pdo->prepare("SELECT COUNT(*) AS n,
                                          TIMESTAMPDIFF(SECOND, NOW(), MIN(created_at) + INTERVAL " . LOGIN_WINDOW_MIN . " MINUTE) AS secs
                                   FROM activity_log
                                   WHERE action = 'auth.login_failed' AND $column = ?
                                     AND created_at > NOW() - INTERVAL " . LOGIN_WINDOW_MIN . " MINUTE");
            $stmt->execute([$value]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row && (int) $row['n'] >= $max) {
                $wait = max($wait, (int) ceil(max(1, (int) $row['secs']) / 60));
            }
        }
    } catch (PDOException $e) {
        error_log('Login limit check skipped: ' . $e->getMessage());
        return 0;
    }
    return $wait;
}

// Check if the form was submitted using POST method
// This ensures the script only processes actual login form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    
    // Sanitize and retrieve login credentials from POST request
    // trim() removes whitespace from beginning and end of username/email
    // ?? '' gives an empty string when a field is missing from the request, so PHP 8.1+
    // prints no "Deprecated: trim()" notice and the empty check below shows the normal error
    $username = trim($_POST['username'] ?? ''); // Can be username or email
    $password = $_POST['password'] ?? ''; // Password as entered by user

    // Basic validation to ensure both fields are provided
    // empty() returns true for null, empty string, 0, false, etc.
    if (empty($username) || empty($password)) {
        // Redirect back to login form with error message if fields are empty
        header('Location: login.php?error=Please enter both username and password');
        exit(); // Stop script execution after redirect
    }

    // Too many wrong passwords recently: don't even check this one (see login_wait_minutes())
    $wait = login_wait_minutes($pdo, $username);
    if ($wait > 0) {
        header('Location: login.php?error=' . urlencode('Too many wrong passwords. For your safety, please wait '
            . $wait . ' minute' . ($wait === 1 ? '' : 's') . ' and try again.'));
        exit();
    }

    try {
        // Prepare SQL statement to find user by username OR email
        // This allows users to login with either their username or email address
        // Uses prepared statements to prevent SQL injection attacks
        // Also fetch status to check if account is active
        $stmt = $pdo->prepare("SELECT id, username, password, role, status FROM users WHERE username = ? OR email = ?");
        
        // Execute the query with the same username parameter for both conditions
        // This searches for a user where either username OR email matches the input
        $stmt->execute([$username, $username]);
        
        // Fetch the user record if found
        // PDO::FETCH_ASSOC returns an associative array with column names as keys
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        // Verify the user exists and the password is correct
        // password_verify() securely compares the plain text password with the hashed password
        // This uses PHP's built-in password hashing functions for security
        if ($user && password_verify($password, $user['password'])) {
            
            // Check if user account is active
            // Inactive users cannot login even with correct credentials
            if ($user['status'] !== 'active') {
                header('Location: login.php?error=Your account has been deactivated. Please contact the administrator.');
                exit();
            }
            
            // Login successful - give the browser a new session id (stops session fixation),
            // then store essential user information in session variables for future requests
            session_regenerate_id(true);
            $_SESSION['user_id'] = $user['id']; // Store user's database ID
            $_SESSION['username'] = $user['username']; // Store username for display
            $_SESSION['role'] = $user['role']; // Store user role (admin, buyer, supplier) for permissions
            if ($user['role'] === 'admin') {
                activity_log($pdo, 'auth.admin_login', 'user', (int) $user['id']);
            }

            // A guest clicked "Add to cart" before signing in: add that item now and show the cart
            $pending = store_take_pending_cart($pdo);
            if ($pending !== null) {
                header('Location: cart.php?' . ($pending[0] ? 'success=' : 'error=') . urlencode($pending[1]));
                exit();
            }

            // Check if there's a redirect parameter (for guests who tried to purchase)
            $redirect = (isset($_GET['redirect']) && is_string($_GET['redirect'])) ? $_GET['redirect'] : 'index.php';

            // Sanitize redirect to prevent open redirect vulnerabilities
            // Only allow redirects to our own shop pages (e.g. product.php?id=12) and checkout
            if ($redirect !== 'checkout.php' && store_safe_return($redirect) === null) {
                $redirect = 'index.php';
            }
            
            // Redirect to appropriate page after successful login
            header('Location: ' . $redirect);
            exit(); // Stop script execution after redirect
            
        } else {
            // Login failed - either user doesn't exist or password is incorrect
            // Don't specify which part failed for security reasons (prevents username enumeration)
            activity_log($pdo, 'auth.login_failed', 'user', $user ? (int) $user['id'] : null,
                'Wrong password or unknown account',
                ['id' => null, 'name' => mb_substr((string) $username, 0, 60), 'role' => '']);
            header('Location: login.php?error=Invalid username or password');
            exit();
        }

    } catch (PDOException $e) {
        // Handle database connection or query errors gracefully
        // Don't expose technical error details to users for security
        // Log the actual error for debugging purposes
        error_log("Login error: " . $e->getMessage());
        
        // Show generic error message to user
        header('Location: login.php?error=Login failed. Please try again.');
        exit();
    }
    
} else {
    // Handle non-POST requests (direct access to this file)
    // Redirect back to login form if accessed incorrectly (e.g., via GET request)
    header('Location: login.php');
    exit();
}
?>
