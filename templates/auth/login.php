<div class="row justify-content-center">
    <div class="col-md-5">
        <div class="card auth-card shadow-sm">
            <div class="card-body p-4">
                <h3 class="card-title text-center mb-4">Sign In</h3>

                <?php if (!empty($errors)): ?>
                    <div class="alert alert-danger">
                        <ul class="mb-0">
                            <?php foreach ($errors as $error): ?>
                                <li><?= e($error) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>

                <form method="post" action="/login">
                    <?= \App\Core\CSRF::field() ?>

                    <div class="form-group">
                        <label for="email">Email Address</label>
                        <input type="email" class="form-control" id="email" name="email" 
                               value="<?= e($email ?? '') ?>" required autofocus>
                    </div>

                    <div class="form-group">
                        <label for="password">Password</label>
                        <input type="password" class="form-control" id="password" name="password" required>
                    </div>

                    <button type="submit" class="btn btn-primary btn-block">Sign In</button>
                </form>

                <p class="text-center mt-3 mb-0">
                    Don't have an account? <a href="/register">Create one</a>
                </p>
            </div>
        </div>
    </div>
</div>
