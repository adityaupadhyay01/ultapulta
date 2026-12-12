<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">
    <title><?= isset($pageTitle) && $pageTitle !== '' ? e($pageTitle) . ' &middot; ULTAPULTA' : 'ULTAPULTA' ?></title>
    <meta name="description" content="ULTAPULTA: lightweight project collaboration and file versioning with immutable history and edit-conflict resolution.">
    <meta name="application-name" content="ULTAPULTA">
    <meta name="theme-color" content="#1f5fa8">
    <link rel="icon" href="/favicon.ico" sizes="any">
    <link rel="icon" href="<?= e(asset('img/favicon.svg')) ?>" type="image/svg+xml">
    <link rel="apple-touch-icon" href="<?= e(asset('img/apple-touch-icon.png')) ?>">
    
    <!-- Bootstrap 4.1 CSS -->
    <link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.1.3/css/bootstrap.min.css" 
          integrity="sha384-MCw98/SFnGE8fJT3GXwEOngsV7Zt27NXFoaoApmYm81iuXoPkFOJwJ8ERdknLPMO" crossorigin="anonymous">
    
    <!-- Custom CSS -->
    <link rel="stylesheet" href="<?= e(asset('css/app.css')) ?>">
</head>
<body>

<!-- Navigation -->
<nav class="navbar navbar-expand-lg navbar-dark bg-dark">
    <div class="container">
        <a class="navbar-brand brand" href="/" aria-label="ULTAPULTA home">
            <svg class="brand-mark" viewBox="0 0 512 512" aria-hidden="true" focusable="false"><path d="M133 150V300A60 60 0 0 0 253 300V212A60 60 0 0 1 373 212V362"/></svg>
            <span class="brand-name">ULTAPULTA</span>
        </a>
        <button class="navbar-toggler" type="button" data-toggle="collapse" data-target="#navbarNav" 
                aria-controls="navbarNav" aria-expanded="false" aria-label="Toggle navigation">
            <span class="navbar-toggler-icon"></span>
        </button>
        <div class="collapse navbar-collapse" id="navbarNav">
            <?php if (\App\Core\Auth::check()): ?>
                <ul class="navbar-nav mr-auto">
                    <li class="nav-item">
                        <a class="nav-link" href="/projects">Projects</a>
                    </li>
                </ul>
                <ul class="navbar-nav">
                    <li class="nav-item dropdown">
                        <a class="nav-link dropdown-toggle" href="#" id="userDropdown" role="button" 
                           data-toggle="dropdown" aria-haspopup="true" aria-expanded="false">
                            <?= e(\App\Core\Auth::name()) ?>
                        </a>
                        <div class="dropdown-menu dropdown-menu-right" aria-labelledby="userDropdown">
                            <form method="post" action="/logout" class="d-inline">
                                <?= \App\Core\CSRF::field() ?>
                                <button type="submit" class="dropdown-item">Sign Out</button>
                            </form>
                        </div>
                    </li>
                </ul>
            <?php else: ?>
                <ul class="navbar-nav ml-auto">
                    <li class="nav-item">
                        <a class="nav-link" href="/login">Sign In</a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="/register">Sign Up</a>
                    </li>
                </ul>
            <?php endif; ?>
        </div>
    </div>
</nav>

<!-- Flash Messages -->
<div class="container mt-3">
    <?php
    $flashTypes = ['success', 'error', 'warning', 'info'];
    foreach ($flashTypes as $type):
        $msg = getFlash($type);
        if ($msg):
            $bsClass = ($type === 'error') ? 'danger' : $type;
    ?>
        <div class="alert alert-<?= $bsClass ?> alert-dismissible fade show" role="alert">
            <?= e($msg) ?>
            <button type="button" class="close" data-dismiss="alert" aria-label="Close">
                <span aria-hidden="true">&times;</span>
            </button>
        </div>
    <?php
        endif;
    endforeach;
    ?>
</div>

<!-- Main Content -->
<main class="container mt-4 mb-5">
    <?= $content ?>
</main>

<!-- Footer -->
<footer class="footer mt-auto py-3 bg-light border-top">
    <div class="container text-center">
        <span class="text-muted"><strong>ULTAPULTA</strong> &middot; Your files. Your versions. Your kind of chaos.</span>
    </div>
</footer>

<!-- jQuery 3.3, Popper.js, Bootstrap 4.1 JS -->
<script src="https://code.jquery.com/jquery-3.3.1.min.js" 
        integrity="sha256-FgpCb/KJQlLNfOu91ta32o/NMZxltwRo8QtmkMRdAu8=" crossorigin="anonymous"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/popper.js/1.14.3/umd/popper.min.js" 
        integrity="sha384-ZMP7rVo3mIykV+2+9J3UJ46jBk0WLaUAdn689aCwoqbBJiSnjAK/l8WvCWPIPm49" crossorigin="anonymous"></script>
<script src="https://stackpath.bootstrapcdn.com/bootstrap/4.1.3/js/bootstrap.min.js" 
        integrity="sha384-ChfqqxuZUCnJSK3+MXmPNIyE6ZbWh2IMqE241rYiqJxyMiZ6OW/JmZQ5stwEULTy" crossorigin="anonymous"></script>

<!-- Custom JS -->
<script src="<?= e(asset('js/app.js')) ?>"></script>
</body>
</html>
