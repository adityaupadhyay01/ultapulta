<?php

namespace App\Core;

/**
 * Template rendering engine.
 */
class View
{
    /** @var string */
    private static $templatePath = null;

    /**
     * Set the template directory path.
     *
     * @param string $path
     * @return void
     */
    public static function setTemplatePath($path)
    {
        self::$templatePath = rtrim($path, '/\\');
    }

    /**
     * Render a template with data.
     *
     * Templates can use $data variables and a layout.
     *
     * @param string $template Template path relative to templates/ (without .php)
     * @param array $data Variables to pass to the template
     * @param string|null $layout Layout template name (default: 'layouts/main')
     * @return void
     */
    public static function render($template, array $data = [], $layout = 'layouts/main')
    {
        $templateDir = self::$templatePath ?: BASE_PATH . '/templates';

        // Every error (errors/403, errors/404, errors/error, ...) shows the same
        // standalone page, without the site layout. Callers still set the status code.
        if (strpos($template, 'errors/') === 0) {
            $template = 'errors/page';
            $layout = null;
            $data = [];
        }

        // Extract data as variables
        extract($data);

        // Capture the template content
        ob_start();
        $templateFile = $templateDir . '/' . $template . '.php';
        if (file_exists($templateFile)) {
            require $templateFile;
        } else {
            echo '<p>Template not found: ' . e($template) . '</p>';
        }
        $content = ob_get_clean();

        // Render within layout if specified
        if ($layout !== null) {
            $layoutFile = $templateDir . '/' . $layout . '.php';
            if (file_exists($layoutFile)) {
                $pageTitle = $data['pageTitle'] ?? null;
                require $layoutFile;
                return;
            }
        }

        // No layout or layout not found — output directly
        echo $content;
    }

    /**
     * Render a template without a layout wrapper.
     *
     * @param string $template
     * @param array $data
     * @return void
     */
    public static function renderPartial($template, array $data = [])
    {
        self::render($template, $data, null);
    }
}
