<div class="row justify-content-center">
    <div class="col-md-5">
        <div class="card auth-card shadow-sm">
            <div class="card-body p-4">
                <h3 class="card-title text-center mb-4">Create Account</h3>

                <?php if (!empty($errors)): ?>
                    <div class="alert alert-danger">
                        <ul class="mb-0">
                            <?php foreach ($errors as $error): ?>
                                <li><?= e($error) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>

                <?php if (!empty($inviteEmail)): ?>
                    <div class="alert alert-info alert-permanent small">
                        You were invited as <strong><?= e($inviteEmail) ?></strong>.
                        Register with this address to accept the invitation.
                    </div>
                <?php endif; ?>

                <form method="post" action="/register">
                    <?= \App\Core\CSRF::field() ?>

                    <div class="form-group">
                        <label for="name">Name</label>
                        <input type="text" class="form-control" id="name" name="name"
                               value="<?= e($name ?? '') ?>" required autofocus
                               minlength="2" maxlength="100" autocomplete="name">
                    </div>

                    <div class="form-group">
                        <label for="email">Email Address</label>
                        <input type="email" class="form-control" id="email" name="email"
                               value="<?= e($email ?? '') ?>" required autocomplete="email">
                    </div>

                    <div class="form-group">
                        <label for="password">Password</label>
                        <input type="password" class="form-control" id="password" name="password" 
                               required minlength="8" autocomplete="new-password">
                        <small class="form-text text-muted">Must be at least 8 characters.</small>
                    </div>

                    <div class="form-group">
                        <label for="password_confirmation">Confirm Password</label>
                        <input type="password" class="form-control" id="password_confirmation" 
                               name="password_confirmation" required>
                    </div>

                    <button type="submit" class="btn btn-primary btn-block">Create Account</button>
                </form>

                <p class="text-center mt-3 mb-0">
                    Already have an account? <a href="/login">Sign in</a>
                </p>
            </div>
        </div>
    </div>
</div>
