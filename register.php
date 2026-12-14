<?php
session_start();

if (isset($_SESSION['user_id'])) {
    header('Location: index.php');
    exit();
}

$preselected_role = $_GET['role'] ?? '';
if (!in_array($preselected_role, ['buyer', 'supplier'], true)) {
    $preselected_role = '';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Create Account - ProStock Marketplace</title>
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
        .register-container {
            display: flex;
            max-width: 1180px;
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
            flex: 0.85;
            background: linear-gradient(145deg, #1e3a8a 0%, #2563eb 60%, #059669 100%);
            padding: 48px 36px;
            display: flex;
            flex-direction: column;
            justify-content: center;
            color: #ffffff;
        }
        .left-side::before {
            content: "";
            position: absolute;
            width: 280px;
            height: 280px;
            border-radius: 50%;
            background: radial-gradient(circle, rgba(255, 255, 255, 0.22), transparent 70%);
            top: -90px;
            right: -90px;
            animation: ecOrbFloat 10s ease-in-out infinite alternate;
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
            .register-container, .left-side::before { animation: none !important; }
            .left-side:hover .brand-logo, .feature-item, .role-card { transition: none !important; transform: none !important; }
        }
        .brand-title {
            font-family: 'Plus Jakarta Sans', 'Inter', sans-serif;
            font-size: 2.1rem;
            font-weight: 800;
            line-height: 1.15;
            margin-bottom: 14px;
            color: #ffffff;
        }
        .brand-subtitle {
            color: #e0f2fe;
            font-size: 0.98rem;
            margin-bottom: 30px;
            line-height: 1.6;
        }
        .features-preview { display: flex; flex-direction: column; gap: 14px; }
        .feature-item {
            display: flex;
            align-items: center;
            gap: 14px;
            padding: 14px 16px;
            background: rgba(255, 255, 255, 0.12);
            border: 1px solid rgba(255, 255, 255, 0.22);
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
            flex: 1.25;
            padding: 40px 44px;
            background: #ffffff;
        }
        .form-container { width: 100%; }
        .form-header { margin-bottom: 24px; }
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

        .form-row {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 16px;
        }
        .form-group { margin-bottom: 16px; }
        .form-label {
            display: block;
            font-weight: 600;
            color: #334155;
            font-size: 0.86rem;
            margin-bottom: 6px;
        }
        .input-group { position: relative; }
        .input-icon {
            position: absolute;
            left: 13px;
            top: 13px;
            color: #64748b;
            font-size: 0.9rem;
            pointer-events: none;
        }
        .form-input {
            width: 100%;
            padding: 10px 14px 10px 38px;
            border: 1px solid #cbd5e1;
            border-radius: 10px;
            font-size: 0.92rem;
            font-family: 'Inter', sans-serif;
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
        .form-help {
            font-size: 0.78rem;
            color: #64748b;
            margin-top: 4px;
        }

        .password-strength { margin-top: 6px; }
        .strength-bar { height: 5px; background: #e2e8f0; border-radius: 999px; overflow: hidden; }
        .strength-fill { height: 100%; width: 0%; transition: width 0.2s ease, background-color 0.2s ease; }
        .strength-fill.very-weak { width: 20%; background: #dc2626; }
        .strength-fill.weak { width: 40%; background: #ea580c; }
        .strength-fill.fair { width: 60%; background: #d97706; }
        .strength-fill.good { width: 80%; background: #2563eb; }
        .strength-fill.strong { width: 100%; background: #059669; }
        .strength-text { font-size: 0.76rem; color: #64748b; margin-top: 3px; font-weight: 600; }

        /* Role Selector Cards */
        .role-selection {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 14px;
        }
        .role-option { position: relative; }
        .role-option input[type="radio"] {
            position: absolute;
            opacity: 0;
            width: 0;
            height: 0;
        }
        .role-card {
            display: flex;
            align-items: flex-start;
            gap: 12px;
            padding: 16px;
            border: 2px solid #e2e8f0;
            border-radius: 12px;
            background: #f8fafc;
            cursor: pointer;
            height: 100%;
            transition: transform 0.24s cubic-bezier(0.22, 1, 0.36, 1), border-color 0.18s ease, background-color 0.18s ease, box-shadow 0.24s ease;
        }
        .role-card:hover {
            border-color: #93c5fd;
            background: #ffffff;
            transform: translateY(-3px);
            box-shadow: 0 10px 20px rgba(15, 23, 42, 0.08);
        }
        .role-option input[type="radio"]:checked + .role-card {
            border-color: #2563eb;
            background: #eff6ff;
            transform: translateY(-2px);
            box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.12), 0 10px 22px rgba(37, 99, 235, 0.10);
        }
        .role-icon {
            width: 40px;
            height: 40px;
            border-radius: 10px;
            background: #ffffff;
            border: 1px solid #e2e8f0;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.15rem;
            flex-shrink: 0;
        }
        .role-content h4 { font-size: 0.96rem; font-weight: 700; color: #0f172a; margin-bottom: 3px; }
        .role-content p { font-size: 0.8rem; color: #475569; margin-bottom: 6px; }
        .role-features { list-style: none; font-size: 0.76rem; color: #64748b; }
        .role-features li::before { content: "✓ "; color: #059669; font-weight: 700; }

        .buyer-fields, .supplier-fields {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            padding: 16px;
            margin-bottom: 16px;
            animation: ecFieldsSlide 0.32s cubic-bezier(0.22, 1, 0.36, 1);
        }
        @keyframes ecFieldsSlide {
            from { opacity: 0; transform: translateY(-8px) scale(0.99); }
            to { opacity: 1; transform: translateY(0) scale(1); }
        }
        .profile-section-title {
            font-size: 0.95rem;
            font-weight: 700;
            color: #0f172a;
            margin-bottom: 12px;
        }

        .checkbox-group {
            display: flex;
            align-items: center;
            gap: 8px;
            font-size: 0.86rem;
            color: #475569;
        }
        .link { color: #2563eb; text-decoration: none; font-weight: 600; }
        .link:hover { text-decoration: underline; }

        .register-btn {
            width: 100%;
            padding: 13px 20px;
            border: none;
            border-radius: 10px;
            background: #059669;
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
        .register-btn:hover { background: #047857; transform: translateY(-1px); }

        .form-footer {
            margin-top: 20px;
            text-align: center;
            font-size: 0.9rem;
            color: #64748b;
        }
        .back-home { margin-top: 8px; }
        .link-secondary { color: #475569; text-decoration: none; font-weight: 600; font-size: 0.86rem; }
        .link-secondary:hover { color: #0f172a; }

        @media (max-width: 900px) {
            .register-container { flex-direction: column; }
            .left-side, .right-side { padding: 28px 22px; }
            .form-row, .role-selection { grid-template-columns: 1fr; }
        }
    </style>
    <meta name="description" content="Create a Buyer or Supplier account on ProStock Marketplace.">
</head>
<body>
    <div class="register-container">
        <div class="left-side">
            <div class="brand-content">
                <div class="brand-logo"><i class="fas fa-shopping-bag"></i></div>
                <h1 class="brand-title">Join ProStock</h1>
                <p class="brand-subtitle">Choose your account role to either shop from verified suppliers or launch your own product catalog.</p>

                <div class="features-preview">
                    <div class="feature-item">
                        <div class="feature-icon"><i class="fas fa-shopping-cart"></i></div>
                        <div class="feature-text">
                            <h4>Buyer Account</h4>
                            <p>Browse the catalog, add to cart, and track order delivery</p>
                        </div>
                    </div>
                    <div class="feature-item">
                        <div class="feature-icon"><i class="fas fa-store"></i></div>
                        <div class="feature-text">
                            <h4>Supplier Account</h4>
                            <p>List products, monitor stock alerts, and export reports</p>
                        </div>
                    </div>
                    <div class="feature-item">
                        <div class="feature-icon"><i class="fas fa-lock"></i></div>
                        <div class="feature-text">
                            <h4>Role-Based Security</h4>
                            <p>Dedicated workspace and permissions per account type</p>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="right-side">
            <div class="form-container">
                <div class="form-header">
                    <h2>Create Your Account</h2>
                    <p>Select Buyer or Supplier below to customize your workspace</p>
                </div>

                <?php if (isset($_GET['error'])): ?>
                    <div class="alert alert-error">
                        <i class="fas fa-exclamation-circle"></i>
                        <div>
                            <strong>Registration Failed</strong>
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

                <form action="register-action.php" method="POST" class="register-form" id="registerForm">
                    <div class="form-row">
                        <div class="form-group">
                            <label for="username" class="form-label">Username</label>
                            <div class="input-group">
                                <span class="input-icon"><i class="fas fa-user"></i></span>
                                <input type="text" id="username" name="username" class="form-input"
                                       placeholder="Enter your username" required minlength="3" maxlength="50">
                            </div>
                            <div class="form-help">3–50 characters</div>
                        </div>

                        <div class="form-group">
                            <label for="email" class="form-label">Email Address</label>
                            <div class="input-group">
                                <span class="input-icon"><i class="fas fa-envelope"></i></span>
                                <input type="email" id="email" name="email" class="form-input"
                                       placeholder="Enter your email address" required>
                            </div>
                            <div class="form-help">Used for order &amp; account notifications</div>
                        </div>
                    </div>

                    <div class="form-row">
                        <div class="form-group">
                            <label for="password" class="form-label">Password</label>
                            <div class="input-group">
                                <span class="input-icon"><i class="fas fa-lock"></i></span>
                                <input type="password" id="password" name="password" class="form-input"
                                       placeholder="Create a strong password" required minlength="6">
                            </div>
                            <div class="password-strength" id="passwordStrength">
                                <div class="strength-bar">
                                    <div class="strength-fill" id="strengthFill"></div>
                                </div>
                                <div class="strength-text" id="strengthText">Password strength</div>
                            </div>
                        </div>

                        <div class="form-group">
                            <label for="confirm_password" class="form-label">Confirm Password</label>
                            <div class="input-group">
                                <span class="input-icon"><i class="fas fa-check-double"></i></span>
                                <input type="password" id="confirm_password" name="confirm_password" class="form-input"
                                       placeholder="Confirm your password" required>
                            </div>
                            <div class="form-help" id="passwordMatch">Passwords must match</div>
                        </div>
                    </div>

                    <div class="form-group">
                        <label class="form-label">Account Role</label>
                        <div class="role-selection">
                            <div class="role-option">
                                <input type="radio" id="buyer" name="role" value="buyer" required <?php echo $preselected_role === 'buyer' ? 'checked' : ''; ?>>
                                <label for="buyer" class="role-card">
                                    <div class="role-icon"><i class="fas fa-shopping-bag text-success"></i></div>
                                    <div class="role-content">
                                        <h4>Buyer Account</h4>
                                        <p>Shop products, manage cart, and track deliveries</p>
                                        <ul class="role-features">
                                            <li>Catalog search &amp; cart</li>
                                            <li>Order tracking &amp; receipts</li>
                                            <li>Saved shipping profile</li>
                                        </ul>
                                    </div>
                                </label>
                            </div>

                            <div class="role-option">
                                <input type="radio" id="supplier" name="role" value="supplier" required <?php echo $preselected_role === 'supplier' ? 'checked' : ''; ?>>
                                <label for="supplier" class="role-card">
                                    <div class="role-icon"><i class="fas fa-store text-primary"></i></div>
                                    <div class="role-content">
                                        <h4>Supplier Account</h4>
                                        <p>Publish products, manage stock, and view analytics</p>
                                        <ul class="role-features">
                                            <li>Product CRUD &amp; photos</li>
                                            <li>Low-stock alerts</li>
                                            <li>Sales &amp; order exports</li>
                                        </ul>
                                    </div>
                                </label>
                            </div>
                        </div>
                    </div>

                    <div class="form-group buyer-fields" id="buyerFields" style="display: none;">
                        <h3 class="profile-section-title"><i class="fas fa-map-marker-alt"></i> Buyer Delivery Details</h3>
                        <div class="form-row">
                            <div class="form-group">
                                <label for="buyer_address" class="form-label">Delivery Address</label>
                                <div class="input-group">
                                    <span class="input-icon"><i class="fas fa-home"></i></span>
                                    <textarea id="buyer_address" name="buyer_address" class="form-input"
                                              placeholder="Enter your complete address" rows="2"></textarea>
                                </div>
                            </div>

                            <div class="form-group">
                                <label for="buyer_phone" class="form-label">Phone Number</label>
                                <div class="input-group">
                                    <span class="input-icon"><i class="fas fa-phone"></i></span>
                                    <input type="tel" id="buyer_phone" name="buyer_phone" class="form-input"
                                           placeholder="Enter your phone number" maxlength="20">
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="form-group supplier-fields" id="supplierFields" style="display: none;">
                        <h3 class="profile-section-title"><i class="fas fa-building"></i> Supplier Store Details</h3>
                        <div class="form-row">
                            <div class="form-group">
                                <label for="supplier_company" class="form-label">Store / Company Name</label>
                                <div class="input-group">
                                    <span class="input-icon"><i class="fas fa-briefcase"></i></span>
                                    <input type="text" id="supplier_company" name="supplier_company" class="form-input"
                                           placeholder="Enter your company name" maxlength="100">
                                </div>
                            </div>

                            <div class="form-group">
                                <label for="supplier_phone" class="form-label">Business Phone</label>
                                <div class="input-group">
                                    <span class="input-icon"><i class="fas fa-phone"></i></span>
                                    <input type="tel" id="supplier_phone" name="supplier_phone" class="form-input"
                                           placeholder="Enter business phone" maxlength="20">
                                </div>
                            </div>
                        </div>

                        <div class="form-group" style="margin-bottom: 0;">
                            <label for="supplier_address" class="form-label">Business Address</label>
                            <div class="input-group">
                                <span class="input-icon"><i class="fas fa-map-pin"></i></span>
                                <textarea id="supplier_address" name="supplier_address" class="form-input"
                                          placeholder="Enter business address" rows="2"></textarea>
                            </div>
                        </div>
                    </div>

                    <div class="form-group">
                        <label class="checkbox-group" for="terms">
                            <input type="checkbox" id="terms" name="terms" required>
                            <span>I agree to the <a href="#" class="link">Terms of Service</a> and <a href="#" class="link">Privacy Policy</a></span>
                        </label>
                    </div>

                    <button type="submit" class="register-btn" id="registerBtn">
                        <span class="btn-text">Create My Account</span>
                        <i class="fas fa-arrow-right"></i>
                    </button>
                </form>

                <div class="form-footer">
                    <p>Already have an account? <a href="login.php" class="link">Sign in here</a></p>
                    <div class="back-home">
                        <a href="index.php" class="link-secondary"><i class="fas fa-arrow-left"></i> Back to Storefront</a>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script>
        const password = document.getElementById('password');
        const confirmPassword = document.getElementById('confirm_password');
        const strengthFill = document.getElementById('strengthFill');
        const strengthText = document.getElementById('strengthText');
        const passwordMatch = document.getElementById('passwordMatch');

        password.addEventListener('input', function() {
            const value = this.value;
            let strength = 0;
            let text = '';
            let className = '';

            if (value.length >= 6) strength++;
            if (value.match(/[a-z]/)) strength++;
            if (value.match(/[A-Z]/)) strength++;
            if (value.match(/[0-9]/)) strength++;
            if (value.match(/[^a-zA-Z0-9]/)) strength++;

            switch (strength) {
                case 0:
                case 1: text = 'Very Weak'; className = 'very-weak'; break;
                case 2: text = 'Weak'; className = 'weak'; break;
                case 3: text = 'Fair'; className = 'fair'; break;
                case 4: text = 'Good'; className = 'good'; break;
                case 5: text = 'Strong'; className = 'strong'; break;
            }
            strengthFill.className = 'strength-fill ' + className;
            strengthText.textContent = text;
        });

        confirmPassword.addEventListener('input', function() {
            if (this.value === password.value && this.value !== '') {
                passwordMatch.textContent = 'Passwords match';
                passwordMatch.style.color = '#059669';
            } else if (this.value !== '') {
                passwordMatch.textContent = 'Passwords do not match';
                passwordMatch.style.color = '#dc2626';
            } else {
                passwordMatch.textContent = 'Passwords must match';
                passwordMatch.style.color = '#64748b';
            }
        });

        const buyerRadio = document.getElementById('buyer');
        const supplierRadio = document.getElementById('supplier');
        const buyerFields = document.getElementById('buyerFields');
        const supplierFields = document.getElementById('supplierFields');

        function toggleProfileFields() {
            if (buyerRadio.checked) {
                buyerFields.style.display = 'block';
                supplierFields.style.display = 'none';
                document.getElementById('buyer_address').required = true;
                document.getElementById('buyer_phone').required = true;
                document.getElementById('supplier_company').required = false;
                document.getElementById('supplier_phone').required = false;
                document.getElementById('supplier_address').required = false;
            } else if (supplierRadio.checked) {
                buyerFields.style.display = 'none';
                supplierFields.style.display = 'block';
                document.getElementById('supplier_company').required = true;
                document.getElementById('supplier_phone').required = true;
                document.getElementById('supplier_address').required = true;
                document.getElementById('buyer_address').required = false;
                document.getElementById('buyer_phone').required = false;
            } else {
                buyerFields.style.display = 'none';
                supplierFields.style.display = 'none';
            }
        }

        buyerRadio.addEventListener('change', toggleProfileFields);
        supplierRadio.addEventListener('change', toggleProfileFields);
        toggleProfileFields();

        document.getElementById('registerForm').addEventListener('submit', function(e) {
            if (password.value !== confirmPassword.value) {
                e.preventDefault();
                alert('Passwords do not match!');
                return false;
            }
        });
    </script>
</body>
</html>
