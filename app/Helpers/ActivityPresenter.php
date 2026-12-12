<?php

namespace App\Helpers;

/**
 * Turns audit_events rows into readable, escaped activity sentences.
 *
 * Example: "Asha uploaded report.pdf (v3) - "Fixed totals"".
 * All user-controlled values are escaped here; templates print the result as HTML.
 */
class ActivityPresenter
{
    /**
     * Filter options for the activity page: key => [label, action prefix].
     */
    const FILTERS = [
        ''              => ['All activity', null],
        'files'         => ['Files', 'file.'],
        'folders'       => ['Folders', 'folder.'],
        'checkpoints'   => ['Checkpoints', 'checkpoint.'],
        'collaborators' => ['Collaborators', 'collaborator.'],
        'project'       => ['Project', 'project.'],
    ];

    /**
     * @param array $event     audit_events row with user_name
     * @param int   $projectId
     * @return string HTML
     */
    public static function describe(array $event, $projectId)
    {
        $meta = !empty($event['metadata']) ? json_decode($event['metadata'], true) : [];
        if (!is_array($meta)) {
            $meta = [];
        }

        $who = '<strong>' . e($event['user_name'] ?? 'Someone') . '</strong>';
        $file = self::fileLink($event, $meta, (int)$projectId);
        $version = isset($meta['version']) ? ' (v' . (int)$meta['version'] . ')' : '';

        switch ($event['action']) {
            case 'file.upload':
                $text = "{$who} uploaded {$file}{$version}";
                break;
            case 'file.replace':
                $text = "{$who} uploaded a new version of {$file}{$version}";
                break;
            case 'file.restore':
                $text = "{$who} restored {$file} to version " . (int)($meta['restored_from_version'] ?? 0)
                    . ' (now v' . (int)($meta['new_version'] ?? 0) . ')';
                break;
            case 'file.conflict':
                $text = "{$who} uploaded a version of {$file} that conflicts with v"
                    . (int)($meta['theirs_version'] ?? 0) . ' (waiting to be resolved)';
                break;
            case 'file.conflict_resolved':
                $resolution = (string)($meta['resolution'] ?? '');
                if ($resolution === 'theirs') {
                    $text = "{$who} resolved a conflict on {$file} by keeping the other version";
                } elseif ($resolution === 'both') {
                    $text = "{$who} resolved a conflict on {$file} by keeping both (copy: " . self::code($meta['copy'] ?? '') . ')';
                } elseif ($resolution === 'merged') {
                    $text = "{$who} merged their changes into {$file}{$version}";
                } else {
                    $text = "{$who} resolved a conflict on {$file} by saving their own version{$version}";
                }
                break;
            case 'file.rename':
            case 'folder.rename':
                $text = "{$who} renamed " . self::code($meta['old_name'] ?? '') . ' to ' . self::code($meta['new_name'] ?? '');
                break;
            case 'file.delete':
                $text = "{$who} moved " . self::code($meta['filename'] ?? '') . ' to Trash';
                break;
            case 'folder.delete':
                $text = "{$who} moved folder " . self::code($meta['filename'] ?? '') . ' to Trash'
                    . (isset($meta['affected_count']) && (int)$meta['affected_count'] > 1
                        ? ' (' . ((int)$meta['affected_count'] - 1) . ' items inside)' : '');
                break;
            case 'file.restore_trash':
            case 'folder.restore_trash':
                $text = "{$who} restored " . self::code($meta['filename'] ?? '') . ' from Trash';
                break;
            case 'file.purge':
                $text = "{$who} permanently deleted " . self::code($meta['filename'] ?? '')
                    . ' (' . (int)($meta['versions'] ?? 0) . ' versions)';
                break;
            case 'folder.create':
                $path = ($meta['path'] ?? '') !== '' ? $meta['path'] . '/' : '';
                $text = "{$who} created folder " . self::code($path . ($meta['folder'] ?? ''));
                break;
            case 'checkpoint.create':
                $text = "{$who} saved checkpoint " . self::checkpointLink($event, $meta, (int)$projectId)
                    . ' (' . (int)($meta['files'] ?? 0) . ' files)';
                break;
            case 'checkpoint.restore':
                $text = "{$who} restored the project to checkpoint " . self::checkpointLink($event, $meta, (int)$projectId)
                    . ' - ' . (int)($meta['changed'] ?? 0) . ' file(s) changed';
                break;
            case 'checkpoint.file_restore':
                $text = "{$who} restored {$file} from checkpoint " . self::code($meta['checkpoint'] ?? '')
                    . ' (now v' . (int)($meta['new_version'] ?? 0) . ')';
                break;
            case 'checkpoint.delete':
                $text = "{$who} deleted checkpoint " . self::code($meta['title'] ?? '');
                break;
            case 'collaborator.invite':
                $text = "{$who} invited " . self::code($meta['email'] ?? '') . ' as ' . e($meta['role'] ?? '');
                break;
            case 'collaborator.regenerate_invite':
                $text = "{$who} issued a new invitation link for " . self::code($meta['email'] ?? '');
                break;
            case 'collaborator.revoke_invite':
                $text = "{$who} revoked the invitation for " . self::code($meta['email'] ?? '');
                break;
            case 'collaborator.accept_invite':
                $text = "{$who} joined the project as " . e($meta['role'] ?? 'a member');
                break;
            case 'collaborator.decline_invite':
                $text = "{$who} declined an invitation";
                break;
            case 'collaborator.remove':
                $text = "{$who} removed a collaborator";
                break;
            case 'collaborator.role_change':
                $text = "{$who} changed a collaborator's role to " . e($meta['new_role'] ?? '');
                break;
            case 'project.create':
                $text = "{$who} created the project";
                break;
            case 'project.update':
                $text = "{$who} updated the project settings";
                break;
            case 'project.delete':
                $text = "{$who} deleted the project";
                break;
            case 'project.restore':
                $text = "{$who} restored the project";
                break;
            case 'project.export_zip':
                $text = "{$who} downloaded " . (isset($meta['path']) ? 'folder ' . self::code($meta['path']) : 'the project') . ' as ZIP';
                break;
            default:
                $text = "{$who} " . e($event['action']);
        }

        if (!empty($meta['note'])) {
            $text .= ' <span class="version-note">- "' . e($meta['note']) . '"</span>';
        }

        return $text;
    }

    /**
     * @param string $value
     * @return string
     */
    private static function code($value)
    {
        return '<code>' . e((string)$value) . '</code>';
    }

    /**
     * Link to the file's history when the event targets a file.
     *
     * @param array $event
     * @param array $meta
     * @param int   $projectId
     * @return string
     */
    private static function fileLink(array $event, array $meta, $projectId)
    {
        $name = (string)($meta['filename'] ?? 'a file');
        if (($event['target_type'] ?? '') === 'file' && !empty($event['target_id'])) {
            return '<a href="/projects/' . $projectId . '/files/' . (int)$event['target_id'] . '/history">' . e($name) . '</a>';
        }
        return self::code($name);
    }

    /**
     * @param array $event
     * @param array $meta
     * @param int   $projectId
     * @return string
     */
    private static function checkpointLink(array $event, array $meta, $projectId)
    {
        $title = (string)($meta['title'] ?? 'checkpoint');
        if (($event['target_type'] ?? '') === 'checkpoint' && !empty($event['target_id'])) {
            return '<a href="/projects/' . $projectId . '/checkpoints/' . (int)$event['target_id'] . '">' . e($title) . '</a>';
        }
        return self::code($title);
    }
}
