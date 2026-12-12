<?php

namespace App\Core;

/**
 * Application bootstrap and lifecycle manager.
 */
class Application
{
    /** @var array */
    private $config;

    /** @var Router */
    private $router;

    /**
     * @param array $config
     */
    public function __construct(array $config)
    {
        $this->config = $config;
        // Available to config() during bootstrap too (Session::start reads trusted_proxies)
        $GLOBALS['app_config'] = $config;

        // All timestamps are generated and stored in UTC; templates convert
        // to APP_DISPLAY_TIMEZONE for display (see formatDate()).
        date_default_timezone_set('UTC');

        // Logging first, so failures during the rest of bootstrap are recorded
        Logger::configure(
            $config['log']['path'] ?? null,
            $config['log']['level'] ?? 'info'
        );
        self::registerErrorHandlers();

        // Configure database
        Database::configure($config['database']);

        // Set template path
        View::setTemplatePath(BASE_PATH . '/templates');

        // Ensure storage directory exists
        $storagePath = $config['storage']['path'];
        if (!is_dir($storagePath)) {
            @mkdir($storagePath, 0750, true);
        }

        // Build router
        $this->router = new Router();
        $this->registerRoutes();
    }

    /**
     * Route PHP warnings and fatal errors to the application log.
     *
     * The PHP error handler returns false so PHP's own error handling
     * (display_errors / log_errors as configured in php.ini) is unchanged.
     *
     * @return void
     */
    public static function registerErrorHandlers()
    {
        set_error_handler(function ($errno, $errstr, $errfile, $errline) {
            // Respect the @ operator and the configured error_reporting level
            if (!(error_reporting() & $errno)) {
                return false;
            }

            $level = 'debug';
            if (in_array($errno, [E_WARNING, E_USER_WARNING, E_CORE_WARNING, E_COMPILE_WARNING, E_RECOVERABLE_ERROR], true)) {
                $level = 'warning';
            } elseif ($errno === E_USER_ERROR) {
                $level = 'error';
            }

            Logger::log($level, 'php.error', [
                'errno'   => $errno,
                'message' => $errstr,
                'file'    => $errfile . ':' . $errline,
            ]);

            return false;
        });

        register_shutdown_function(function () {
            $error = error_get_last();
            $fatalTypes = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR];
            if ($error !== null && in_array($error['type'], $fatalTypes, true)) {
                Logger::critical('php.fatal', [
                    'errno'   => $error['type'],
                    'message' => $error['message'],
                    'file'    => $error['file'] . ':' . $error['line'],
                ]);
            }
        });
    }

    /**
     * Register all application routes.
     *
     * @return void
     */
    private function registerRoutes()
    {
        $r = $this->router;

        // -- Public / Auth --
        $r->get('/', 'AuthController@home');
        $r->get('/login', 'AuthController@showLogin');
        $r->post('/login', 'AuthController@login');
        $r->get('/register', 'AuthController@showRegister');
        $r->post('/register', 'AuthController@register');
        $r->post('/logout', 'AuthController@logout');

        // -- Projects --
        $r->get('/projects', 'ProjectController@index');
        $r->get('/projects/create', 'ProjectController@create');
        $r->post('/projects', 'ProjectController@store');
        $r->get('/projects/{id}/activity', 'ProjectController@activity');
        $r->get('/projects/{id}/settings', 'ProjectController@settings');
        $r->post('/projects/{id}/update', 'ProjectController@update');
        $r->post('/projects/{id}/delete', 'ProjectController@delete');
        $r->post('/projects/{id}/restore', 'ProjectController@restore');

        // -- Files --
        $r->get('/projects/{id}/files', 'FileController@browse');
        $r->post('/projects/{id}/files/upload', 'FileController@upload');
        $r->post('/projects/{id}/files/create-folder', 'FileController@createFolder');
        $r->get('/projects/{id}/files/{fileId}/download', 'FileController@download');
        $r->get('/projects/{id}/files/{fileId}/preview', 'FileController@preview');
        $r->get('/projects/{id}/files/{fileId}/history', 'FileController@history');
        $r->get('/projects/{id}/files/{fileId}/versions/{versionId}/download', 'FileController@downloadVersion');
        $r->post('/projects/{id}/files/{fileId}/restore/{versionId}', 'FileController@restoreVersion');
        $r->post('/projects/{id}/files/{fileId}/replace', 'FileController@replace');
        $r->post('/projects/{id}/files/{fileId}/rename', 'FileController@rename');
        $r->post('/projects/{id}/files/{fileId}/delete', 'FileController@delete');
        $r->get('/projects/{id}/download-zip', 'FileController@downloadZip');

        // -- Collaborators --
        $r->get('/projects/{id}/collaborators', 'CollaboratorController@index');
        $r->post('/projects/{id}/collaborators/invite', 'CollaboratorController@invite');
        $r->post('/projects/{id}/collaborators/invitations/{inviteId}/revoke', 'CollaboratorController@revokeInvitation');
        $r->post('/projects/{id}/collaborators/invitations/{inviteId}/regenerate', 'CollaboratorController@regenerateInvitation');

        // -- Trash (editor: view/restore; owner: delete permanently) --
        $r->get('/projects/{id}/trash', 'TrashController@index');
        $r->post('/projects/{id}/trash/{fileId}/restore', 'TrashController@restore');
        $r->post('/projects/{id}/trash/{fileId}/purge', 'TrashController@purge');

        // -- Edit conflicts (only the uploader, while editor or owner) --
        $r->get('/projects/{id}/conflicts/{conflictId}', 'ConflictController@show');
        $r->get('/projects/{id}/conflicts/{conflictId}/download', 'ConflictController@download');
        $r->post('/projects/{id}/conflicts/{conflictId}/resolve', 'ConflictController@resolve');

        // -- Checkpoints (viewer: browse/download; editor: create; owner: restore/delete) --
        $r->get('/projects/{id}/checkpoints', 'CheckpointController@index');
        $r->post('/projects/{id}/checkpoints', 'CheckpointController@store');
        $r->get('/projects/{id}/checkpoints/{checkpointId}', 'CheckpointController@show');
        $r->get('/projects/{id}/checkpoints/{checkpointId}/download', 'CheckpointController@download');
        $r->post('/projects/{id}/checkpoints/{checkpointId}/restore', 'CheckpointController@restore');
        $r->post('/projects/{id}/checkpoints/{checkpointId}/delete', 'CheckpointController@delete');
        $r->post('/projects/{id}/collaborators/{memberId}/remove', 'CollaboratorController@remove');
        $r->post('/projects/{id}/collaborators/{memberId}/role', 'CollaboratorController@updateRole');

        // -- Invitations --
        $r->get('/invitations/{token}', 'CollaboratorController@showInvitation');
        $r->post('/invitations/{token}/accept', 'CollaboratorController@acceptInvitation');
        $r->post('/invitations/{token}/decline', 'CollaboratorController@declineInvitation');
    }

    /**
     * Run the application — dispatch the current request.
     *
     * @return void
     */
    public function run()
    {
        // Store config globally for access
        $GLOBALS['app_config'] = $this->config;

        // Determine request method and URI
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $uri = $_GET['_url'] ?? '/';

        // Strip query string from _url if present
        if (($pos = strpos($uri, '?')) !== false) {
            $uri = substr($uri, 0, $pos);
        }

        self::sendSecurityHeaders();

        if (self::inMaintenance($this->config)) {
            self::sendMaintenance();
            return;
        }

        // Health check for uptime monitors / load balancers: no session data, no details
        if (($method === 'GET' || $method === 'HEAD') && '/' . trim($uri, '/') === '/health') {
            self::sendHealth($this->config);
            return;
        }

        // Sessions start only for real pages: monitors polling /health and requests
        // answered by maintenance mode get no cookie and leave no session file.
        Session::start(
            $this->config['session']['lifetime'] ?? 7200,
            $this->config['session']['secure'] ?? null,
            $this->config['session']['samesite'] ?? 'Lax'
        );

        // A body larger than post_max_size arrives with empty $_POST/$_FILES,
        // which would otherwise surface as a misleading CSRF failure.
        if (isOversizedPost($_SERVER, $_POST, $_FILES)) {
            $this->handleOversizedPost();
            return;
        }

        // Dispatch
        try {
            $this->router->dispatch($method, $uri);
        } catch (\Throwable $e) {
            $this->handleError($e);
        }
    }

    /**
     * Security headers for every dynamic response.
     *
     * The CSP allows only this origin plus the three CDNs used for jQuery, Popper
     * and Bootstrap (all loaded with SRI). There are no inline scripts; inline
     * style attributes are still used by a few templates, hence 'unsafe-inline'
     * for styles only. File downloads replace this header with a stricter
     * sandbox policy (FileController::sendFileDownload).
     *
     * @return void
     */
    public static function sendSecurityHeaders()
    {
        if (headers_sent()) {
            return;
        }

        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: SAMEORIGIN');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header("Content-Security-Policy: default-src 'self'; "
            . "script-src 'self' https://code.jquery.com https://cdnjs.cloudflare.com https://stackpath.bootstrapcdn.com; "
            . "style-src 'self' 'unsafe-inline' https://stackpath.bootstrapcdn.com; "
            . "img-src 'self' data:; font-src 'self'; connect-src 'self'; "
            . "form-action 'self'; frame-ancestors 'self'; base-uri 'self'; object-src 'none'");
    }

    /**
     * @param array $config
     * @return bool
     */
    public static function inMaintenance(array $config)
    {
        $flag = $config['maintenance_file'] ?? '';
        return $flag !== '' && is_file($flag);
    }

    /**
     * 503 while maintenance mode is on (JSON for AJAX callers).
     *
     * @return void
     */
    private static function sendMaintenance()
    {
        if (!headers_sent()) {
            header('Retry-After: 300');
            header('Cache-Control: no-store');
        }
        if (wantsJson()) {
            jsonResponse(['ok' => false, 'error' => 'The site is under maintenance. Please try again shortly.'], 503);
        }
        http_response_code(503);
        View::render('errors/error', ['code' => 503]);
    }

    /**
     * GET /health: 200 {"status":"ok"} when the database answers and storage is
     * writable, otherwise 503 {"status":"fail"}. Reasons go to the log only.
     *
     * @param array $config
     * @return void
     */
    private static function sendHealth(array $config)
    {
        $problems = [];
        try {
            Database::connection()->query('SELECT 1')->fetchColumn();
        } catch (\Throwable $e) {
            $problems[] = 'database';
        }
        $storage = $config['storage']['path'] ?? '';
        if ($storage === '' || !is_dir($storage) || !is_writable($storage)) {
            $problems[] = 'storage';
        }
        if ($problems) {
            Logger::error('health.failed', ['checks' => $problems]);
        }
        if (!headers_sent()) {
            http_response_code($problems ? 503 : 200);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
        }
        echo json_encode(['status' => $problems ? 'fail' : 'ok']);
    }

    /**
     * Respond to a POST that exceeded post_max_size with a clear message.
     *
     * No state is changed, so no CSRF check is needed for this response.
     *
     * @return void
     */
    private function handleOversizedPost()
    {
        $contentLength = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
        $limit = effectiveUploadLimit();

        Logger::warning('upload.post_too_large', [
            'content_length' => $contentLength,
            'post_max_size'  => ini_get('post_max_size'),
        ]);

        $message = 'The upload (' . formatFileSize($contentLength) . ') is larger than the maximum upload size of '
            . formatFileSize($limit) . '. Nothing was saved.';

        if (wantsJson()) {
            jsonResponse(['ok' => false, 'error' => $message], 413);
        }

        flash('error', $message);

        $back = '/projects';
        $referer = $_SERVER['HTTP_REFERER'] ?? '';
        if ($referer !== '') {
            $path = parse_url($referer, PHP_URL_PATH);
            $query = parse_url($referer, PHP_URL_QUERY);
            if (is_string($path) && $path !== '') {
                $back = safeRedirectPath($path . ($query ? '?' . $query : ''));
            }
        }

        redirect($back);
    }

    /**
     * Handle application errors.
     *
     * @param \Throwable $e
     * @return void
     */
    private function handleError($e)
    {
        Logger::exception($e, 'unhandled_exception', [], 'error');

        if (Database::inTransaction()) {
            try {
                Database::rollBack();
            } catch (\Throwable $ignored) {
            }
        }

        if (!headers_sent()) {
            http_response_code(500);
        }

        // Drop anything a half-rendered page had already produced, so the error page stands alone
        if (!headers_sent()) {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
        }

        if ($this->config['debug']) {
            echo '<h1>Application Error</h1>';
            echo '<p>' . htmlspecialchars($e->getMessage()) . '</p>';
            echo '<pre>' . htmlspecialchars($e->getTraceAsString()) . '</pre>';
        } else {
            View::render('errors/error', [
                'code'      => 500,
                'message'   => 'Something went wrong. Please try again later.',
                'reference' => Logger::requestId(),
            ]);
        }
    }
}
