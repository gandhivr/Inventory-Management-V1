<?php
session_start();

if (isset($_SESSION['user_id'])) {
    header('Location: index.php');
    exit();
}

// Show the demo admin credentials ONLY during local development.
$remote_addr = $_SERVER['REMOTE_ADDR'] ?? '';
$request_host = strtolower(preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? ''));
$show_demo_accounts = in_array($remote_addr, ['127.0.0.1', '::1'], true)
    && in_array($request_host, ['localhost', '127.0.0.1', '[::1]'], true);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sign In - ProStock Marketplace</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=Plus+Jakarta+Sans:wght@600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
            background: #f1f5f9;
            min-height: 100vh;
            color: #0f172a;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 24px;
        }
        .login-container {
            display: flex;
            max-width: 1060px;
            width: 100%;
            background: #ffffff;
            border-radius: 20px;
            border: 1px solid #e2e8f0;
            box-shadow: 0 20px 45px rgba(15, 23, 42, 0.08);
            overflow: hidden;
            animation: ecAuthCardIn 0.55s cubic-bezier(0.22, 1, 0.36, 1);
        }
        .left-side {
            position: relative;
            overflow: hidden;
            flex: 0.95;
            background: linear-gradient(145deg, #1e3a8a 0%, #2563eb 60%, #0284c7 100%);
            padding: 48px 40px;
            display: flex;
            flex-direction: column;
            justify-content: center;
            color: #ffffff;
        }
        .left-side::before {
            content: "";
            position: absolute;
            width: 260px;
            height: 260px;
            border-radius: 50%;
            background: radial-gradient(circle, rgba(255, 255, 255, 0.22), transparent 70%);
            top: -80px;
            right: -80px;
            animation: ecOrbFloat 9s ease-in-out infinite alternate;
            pointer-events: none;
        }
        .left-side > * { position: relative; z-index: 1; }
        .brand-logo {
            width: 56px;
            height: 56px;
            border-radius: 14px;
            background: rgba(255, 255, 255, 0.18);
            border: 1px solid rgba(255, 255, 255, 0.3);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.5rem;
            margin-bottom: 24px;
            transition: transform 0.35s cubic-bezier(0.22, 1, 0.36, 1);
        }
        .left-side:hover .brand-logo {
            transform: perspective(600px) rotateY(-16deg) scale(1.06);
        }
        @keyframes ecAuthCardIn {
            from { opacity: 0; transform: perspective(1000px) translateY(20px) rotateX(4deg) scale(0.98); }
            to { opacity: 1; transform: none; }
        }
        @keyframes ecOrbFloat {
            0% { transform: translate3d(0, 0, 0) scale(1); }
            100% { transform: translate3d(-24px, 24px, 0) scale(1.15); }
        }
        @media (prefers-reduced-motion: reduce) {
            .login-container, .left-side::before { animation: none !important; }
            .left-side:hover .brand-logo, .feature-item, .login-btn { transition: none !important; transform: none !important; }
        }
        .brand-title {
            font-family: 'Plus Jakarta Sans', 'Inter', sans-serif;
            font-size: 2.2rem;
            font-weight: 800;
            line-height: 1.15;
            margin-bottom: 14px;
            color: #ffffff;
        }
        .brand-subtitle {
            color: #e0f2fe;
            font-size: 1rem;
            margin-bottom: 32px;
            line-height: 1.6;
        }
        .features-preview {
            display: flex;
            flex-direction: column;
            gap: 14px;
        }
        .feature-item {
            display: flex;
            align-items: center;
            gap: 14px;
            padding: 14px 16px;
            background: rgba(255, 255, 255, 0.12);
            border: 1px solid rgba(255, 255, 255, 0.2);
            border-radius: 12px;
            transition: transform 0.25s cubic-bezier(0.22, 1, 0.36, 1), background-color 0.2s ease;
        }
        .feature-item:hover {
            transform: translateX(6px) translateY(-2px);
            background: rgba(255, 255, 255, 0.20);
        }
        .feature-icon {
            width: 38px;
            height: 38px;
            border-radius: 9px;
            background: rgba(255, 255, 255, 0.2);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1rem;
            flex-shrink: 0;
        }
        .feature-text h4 { font-size: 0.95rem; font-weight: 700; color: #ffffff; margin-bottom: 2px; }
        .feature-text p { font-size: 0.82rem; color: #dbeafe; }

        .right-side {
            flex: 1.1;
            padding: 48px 44px;
            background: #ffffff;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .form-container { width: 100%; max-width: 420px; }
        .form-header { margin-bottom: 28px; }
        .form-header h2 {
            font-family: 'Plus Jakarta Sans', 'Inter', sans-serif;
            font-size: 1.75rem;
            font-weight: 800;
            color: #0f172a;
            margin-bottom: 6px;
        }
        .form-header p { color: #64748b; font-size: 0.94rem; }

        .alert {
            display: flex;
            align-items: flex-start;
            gap: 12px;
            padding: 12px 14px;
            border-radius: 10px;
            margin-bottom: 20px;
            font-size: 0.9rem;
        }
        .alert-error { background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; }
        .alert-success { background: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46; }
        .alert strong { display: block; margin-bottom: 2px; }

        .form-group { margin-bottom: 18px; }
        .form-label {
            display: block;
            font-weight: 600;
            color: #334155;
            font-size: 0.88rem;
            margin-bottom: 6px;
        }
        .input-group { position: relative; }
        .input-icon {
            position: absolute;
            left: 14px;
            top: 50%;
            transform: translateY(-50%);
            color: #64748b;
            font-size: 0.92rem;
            pointer-events: none;
        }
        .form-input {
            width: 100%;
            padding: 12px 14px 12px 42px;
            border: 1px solid #cbd5e1;
            border-radius: 10px;
            font-size: 0.95rem;
            color: #0f172a;
            background: #f8fafc;
            transition: border-color 0.15s ease, box-shadow 0.15s ease, background-color 0.15s ease;
        }
        .form-input:focus {
            outline: none;
            background: #ffffff;
            border-color: #2563eb;
            box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.12);
        }
        .form-options {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 22px;
            font-size: 0.86rem;
        }
        .checkbox-group { display: flex; align-items: center; gap: 8px; color: #475569; }
        .forgot-link, .link { color: #2563eb; text-decoration: none; font-weight: 600; }
        .forgot-link:hover, .link:hover { text-decoration: underline; }

        .login-btn {
            width: 100%;
            padding: 13px 20px;
            border: none;
            border-radius: 10px;
            background: #2563eb;
            color: #ffffff;
            font-size: 0.98rem;
            font-weight: 700;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            transition: background-color 0.15s ease, transform 0.15s ease;
        }
        .login-btn:hover { background: #1d4ed8; transform: translateY(-1px); }
        .login-btn:disabled { opacity: 0.7; cursor: not-allowed; }

        .demo-section {
            margin-top: 24px;
            padding: 16px;
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
        }
        .demo-header {
            display: flex;
            align-items: center;
            gap: 8px;
            margin-bottom: 10px;
            font-size: 0.88rem;
            font-weight: 700;
            color: #0f172a;
        }
        .demo-account {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
            padding: 10px 12px;
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            margin-bottom: 10px;
        }
        .demo-role { display: flex; align-items: center; gap: 8px; }
        .demo-role h4 { font-size: 0.85rem; color: #0f172a; }
        .demo-role p { font-size: 0.76rem; color: #64748b; }
        .demo-credentials { display: flex; gap: 6px; }
        .credential-value {
            background: #eff6ff;
            color: #1d4ed8;
            border: 1px solid #bfdbfe;
            padding: 3px 8px;
            border-radius: 6px;
            font-size: 0.8rem;
            font-weight: 600;
            cursor: pointer;
        }
        .credential-value:hover { background: #dbeafe; }
        .demo-note {
            font-size: 0.8rem;
            color: #475569;
            display: flex;
            align-items: center;
            gap: 6px;
        }

        .form-footer {
            margin-top: 24px;
            text-align: center;
            font-size: 0.9rem;
            color: #64748b;
        }
        .back-home { margin-top: 10px; }
        .link-secondary { color: #475569; text-decoration: none; font-weight: 600; font-size: 0.86rem; }
        .link-secondary:hover { color: #0f172a; }

        @media (max-width: 860px) {
            .login-container { flex-direction: column; }
            .left-side, .right-side { padding: 32px 24px; }
        }
    </style>
    <meta name="description" content="Sign in to ProStock as a Buyer, Supplier, or Admin.">
</head>
<body>
    <div class="login-container">
        <div class="left-side">
            <div class="brand-content">
                <div class="brand-logo"><i class="fas fa-shopping-bag"></i></div>
                <h1 class="brand-title">Welcome back to ProStock</h1>
                <p class="brand-subtitle">One account automatically routes you to your dedicated Buyer storefront, Supplier seller hub, or Admin control center.</p>

                <div class="features-preview">
                    <div class="feature-item">
                        <div class="feature-icon"><i class="fas fa-shopping-cart"></i></div>
                        <div class="feature-text">
                            <h4>Buyers</h4>
                            <p>Browse products, manage your cart, and track orders</p>
                        </div>
                    </div>
                    <div class="feature-item">
                        <div class="feature-icon"><i class="fas fa-store"></i></div>
                        <div class="feature-text">
                            <h4>Suppliers</h4>
                            <p>Manage inventory, fulfill orders, and track revenue</p>
                        </div>
                    </div>
                    <div class="feature-item">
                        <div class="feature-icon"><i class="fas fa-shield-alt"></i></div>
                        <div class="feature-text">
                            <h4>Administrators</h4>
                            <p>Full oversight of users, catalog, orders, and reports</p>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="right-side">
            <div class="form-container">
                <div class="form-header">
                    <h2>Sign In</h2>
                    <p>Enter your username or email to access your workspace</p>
                </div>

                <?php if (isset($_GET['error'])): ?>
                    <div class="alert alert-error">
                        <i class="fas fa-exclamation-circle"></i>
                        <div>
                            <strong>Login Failed</strong>
                            <p><?php echo htmlspecialchars($_GET['error']); ?></p>
                        </div>
                    </div>
                <?php endif; ?>

                <?php if (isset($_GET['success'])): ?>
                    <div class="alert alert-success">
                        <i class="fas fa-check-circle"></i>
                        <div>
                            <strong>Success</strong>
                            <p><?php echo htmlspecialchars($_GET['success']); ?></p>
                        </div>
                    </div>
                <?php endif; ?>

                <?php if (isset($_GET['notice']) && is_string($_GET['notice'])): ?>
                    <div class="alert alert-success">
                        <i class="fas fa-cart-plus"></i>
                        <div>
                            <strong>Almost there</strong>
                            <p><?php echo htmlspecialchars($_GET['notice']); ?></p>
                        </div>
                    </div>
                <?php endif; ?>

                <form action="login-action.php<?php echo isset($_GET['redirect']) ? '?redirect=' . urlencode($_GET['redirect']) : ''; ?>" method="POST" class="login-form" id="loginForm">
                    <div class="form-group">
                        <label for="username" class="form-label">Username or Email</label>
                        <div class="input-group">
                            <span class="input-icon"><i class="fas fa-user"></i></span>
                            <input type="text" id="username" name="username" class="form-input"
                                   placeholder="Enter your username or email" required>
                        </div>
                    </div>

                    <div class="form-group">
                        <label for="password" class="form-label">Password</label>
                        <div class="input-group">
                            <span class="input-icon"><i class="fas fa-lock"></i></span>
                            <input type="password" id="password" name="password" class="form-input"
                                   placeholder="Enter your password" required>
                        </div>
                    </div>

                    <div class="form-options">
                        <label class="checkbox-group" for="remember">
                            <input type="checkbox" id="remember" name="remember">
                            <span>Remember me</span>
                        </label>
                        <a href="register.php" class="forgot-link">Need an account?</a>
                    </div>

                    <button type="submit" class="login-btn" id="loginBtn">
                        <span class="btn-text">Sign In</span>
                        <i class="fas fa-arrow-right"></i>
                    </button>
                </form>

                <?php if ($show_demo_accounts): // Local development only - never shown on the live site ?>
                <div class="demo-section">
                    <div class="demo-header">
                        <i class="fas fa-key text-primary"></i>
                        <span>Local Demo Admin (click to auto-fill)</span>
                    </div>
                    <div class="demo-account">
                        <div class="demo-role">
                            <div>
                                <h4>Admin Account</h4>
                                <p>Full system management</p>
                            </div>
                        </div>
                        <div class="demo-credentials">
                            <code class="credential-value" onclick="fillCredentials('admin', 'admin123')">admin</code>
                            <code class="credential-value" onclick="fillCredentials('admin', 'admin123')">admin123</code>
                        </div>
                    </div>
                    <div class="demo-note">
                        <i class="fas fa-info-circle"></i>
                        <span>Register as a <strong>Buyer</strong> or <strong>Supplier</strong> to test shopping &amp; seller tools.</span>
                    </div>
                </div>
                <?php endif; ?>

                <div class="form-footer">
                    <p>Don't have an account? <a href="register.php" class="link">Create one here</a></p>
                    <div class="back-home">
                        <a href="index.php" class="link-secondary"><i class="fas fa-arrow-left"></i> Back to Storefront</a>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script>
        function fillCredentials(username, password) {
            const usernameField = document.getElementById('username');
            const passwordField = document.getElementById('password');
            usernameField.value = username;
            passwordField.value = password;
            usernameField.style.background = '#ecfdf5';
            passwordField.style.background = '#ecfdf5';
            setTimeout(() => {
                usernameField.style.background = '';
                passwordField.style.background = '';
            }, 900);
        }

        document.getElementById('loginForm').addEventListener('submit', function(e) {
            const username = document.getElementById('username').value.trim();
            const password = document.getElementById('password').value.trim();
            if (!username || !password) {
                e.preventDefault();
                alert('Please fill in all fields');
                return false;
            }
            const btn = document.getElementById('loginBtn');
            btn.innerHTML = '<span>Signing In...</span><i class="fas fa-spinner fa-spin"></i>';
            btn.disabled = true;
        });
    </script>
</body>
</html>
