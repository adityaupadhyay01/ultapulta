<?php
/**
 * Project header + tab navigation shared by every project page.
 *
 * @var array       $project
 * @var string      $userRole  owner | editor | viewer
 * @var string      $active    files | checkpoints | activity | collaborators | trash | settings
 * @var array|null  $storageUsage Optional, shows a one-line usage summary
 */
$pid = (int)$project['id'];
$isEditorOrOwner = in_array($userRole, ['editor', 'owner'], true);
$isOwner = ($userRole === 'owner');
$roleBadge = $userRole === 'owner' ? 'primary' : ($userRole === 'editor' ? 'success' : 'secondary');

$tabs = [
    'files'         => ['label' => 'Files', 'href' => "/projects/{$pid}/files", 'show' => true],
    'checkpoints'   => ['label' => 'Checkpoints', 'href' => "/projects/{$pid}/checkpoints", 'show' => true],
    'activity'      => ['label' => 'Activity', 'href' => "/projects/{$pid}/activity", 'show' => true],
    'collaborators' => ['label' => 'Collaborators', 'href' => "/projects/{$pid}/collaborators", 'show' => true],
    'trash'         => ['label' => 'Trash', 'href' => "/projects/{$pid}/trash", 'show' => $isEditorOrOwner],
    'settings'      => ['label' => 'Settings', 'href' => "/projects/{$pid}/settings", 'show' => $isOwner],
];
?>
<div class="page-header">
    <div>
        <h2><?= e($project['name']) ?></h2>
        <?php if (!empty($project['description'])): ?>
            <p class="text-muted mb-0"><?= e($project['description']) ?></p>
        <?php endif; ?>
    </div>
    <div class="text-right">
        <span class="badge badge-<?= $roleBadge ?> badge-role text-uppercase"
              title="<?= e(roleDescription($userRole)) ?>"><?= e($userRole) ?></span>
        <?php if (!empty($storageUsage)): ?>
            <div class="text-muted small mt-1">
                <?= e((string)$storageUsage['file_count']) ?> file<?= (int)$storageUsage['file_count'] === 1 ? '' : 's' ?> &bull;
                <?= formatFileSize((int)$storageUsage['active_bytes']) ?> current
                (<?= formatFileSize((int)$storageUsage['total_version_bytes']) ?> incl. history)
            </div>
        <?php endif; ?>
    </div>
</div>

<ul class="nav project-nav" role="navigation" aria-label="Project sections">
    <?php foreach ($tabs as $key => $tab): ?>
        <?php if ($tab['show']): ?>
            <li class="nav-item">
                <a class="nav-link<?= $active === $key ? ' active' : '' ?>" href="<?= e($tab['href']) ?>"
                   <?= $active === $key ? 'aria-current="page"' : '' ?>><?= e($tab['label']) ?></a>
            </li>
        <?php endif; ?>
    <?php endforeach; ?>
</ul>
<?php if ($userRole === 'viewer'): ?>
    <p class="text-muted small mb-3">You have view-only access to this project.</p>
<?php endif; ?>
