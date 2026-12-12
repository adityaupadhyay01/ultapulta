<?php
/**
 * The one error page for every error status (403, 404, 410, 419, 429, 500, 503).
 * Rendered without the site layout; the HTTP status code is set by the caller
 * and only read here to pick the one-line reason under the fixed text.
 */
$status = (int)http_response_code();
$reasons = [
    400 => 'Request galat hai (400)',
    403 => 'Ijazat nahi hai (403)',
    404 => 'Page nahi mila (404)',
    410 => 'Ye link ab kaam nahi karta (410)',
    413 => 'File bahut badi hai (413)',
    419 => 'Page purana ho gaya, reload karke dobara try karo (419)',
    429 => 'Bahut zyada koshish, thodi der baad aana (429)',
    500 => 'Server mein gadbad hai (500)',
    503 => 'Abhi maintenance chal raha hai, thodi der baad aana (503)',
];
$reason = $reasons[$status] ?? ($status >= 400 ? 'Error ' . $status : null);
?>
<!DOCTYPE html>
<html lang="hi-Latn">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Khel khatam &middot; ULTAPULTA</title>
    <link rel="icon" href="/favicon.ico" sizes="any">
    <link rel="icon" href="/assets/img/favicon.svg" type="image/svg+xml">
    <style>
        html, body {
            margin: 0;
            height: 100%;
            background: #fff;
            color: #000;
            font-family: Arial, Helvetica, sans-serif;
        }
        .error-page {
            min-height: 100%;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            text-align: center;
            padding: 20px;
            box-sizing: border-box;
        }
        .error-page h1 {
            font-size: 48px;
            margin: 0 0 16px;
        }
        .error-page p {
            font-size: 20px;
            margin: 4px 0;
        }
        .error-page .error-reason {
            font-size: 16px;
            margin-top: 24px;
            color: #333;
        }
        .error-page a {
            margin-top: 16px;
            font-size: 16px;
            color: #1f5fa8;
        }
    </style>
</head>
<body>
    <main class="error-page">
        <h1>Khel khatam</h1>
        <p>Khel khatam hua.</p>
        <p>Error aa gaya.</p>
        <?php if ($reason !== null): ?>
            <p class="error-reason"><?= htmlspecialchars($reason, ENT_QUOTES, 'UTF-8') ?></p>
        <?php endif; ?>
        <a href="/">Wapas jao</a>
    </main>
</body>
</html>
