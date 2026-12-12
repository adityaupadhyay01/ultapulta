<?php
/**
 * Project Settings Template
 *
 * @var array $project
 * @var array $storageUsage
 * @var int   $retentionDays
 */
?>
<?php projectNav($project, 'owner', 'settings'); ?>

<!-- Storage Usage Card -->
<?php if (!empty($storageUsage)): ?>
<?php
    $total = max(1, (int)$storageUsage['total_version_bytes']);
    $segments = [
        ['Current files', (int)$storageUsage['active_bytes'], 'bg-primary'],
        ['Older versions', (int)$storageUsage['history_bytes'], 'bg-info'],
        ['Trash', (int)$storageUsage['trash_bytes'], 'bg-secondary'],
    ];
?>
<div class="card mb-4">
    <div class="card-header">
        <h5 class="mb-0">Storage Usage</h5>
    </div>
    <div class="card-body">
        <div class="progress storage-bar mb-3" aria-label="Storage breakdown">
            <?php foreach ($segments as $segment): ?>
                <?php if ($segment[1] > 0): ?>
                    <div class="progress-bar <?= $segment[2] ?>" role="progressbar"
                         style="width: <?= round($segment[1] / $total * 100, 2) ?>%"
                         title="<?= e($segment[0] . ': ' . formatFileSize($segment[1])) ?>"></div>
                <?php endif; ?>
            <?php endforeach; ?>
        </div>
        <div class="row text-center">
            <div class="col-6 col-md-3 mb-2 mb-md-0">
                <div class="h5 mb-0"><?= formatFileSize((int)$storageUsage['active_bytes']) ?></div>
                <small class="text-muted"><span class="badge bg-primary">&nbsp;</span> Current files (<?= (int)$storageUsage['file_count'] ?>)</small>
            </div>
            <div class="col-6 col-md-3 mb-2 mb-md-0">
                <div class="h5 mb-0"><?= formatFileSize((int)$storageUsage['history_bytes']) ?></div>
                <small class="text-muted"><span class="badge bg-info">&nbsp;</span> Older versions</small>
            </div>
            <div class="col-6 col-md-3">
                <div class="h5 mb-0"><?= formatFileSize((int)$storageUsage['trash_bytes']) ?></div>
                <small class="text-muted"><span class="badge bg-secondary">&nbsp;</span> In Trash (<?= (int)$storageUsage['trash_file_count'] ?> files)</small>
            </div>
            <div class="col-6 col-md-3">
                <div class="h5 mb-0"><?= formatFileSize((int)$storageUsage['total_version_bytes']) ?></div>
                <small class="text-muted">Total stored (<?= (int)$storageUsage['version_count'] ?> versions)</small>
            </div>
        </div>
        <p class="text-muted small mb-0 mt-3">
            Every version of every file is kept. Space is freed only by deleting items permanently from
            <a href="/projects/<?= e($project['id']) ?>/trash">Trash</a> or by deleting the project.
        </p>
    </div>
</div>
<?php endif; ?>

<!-- General Settings -->
<div class="card mb-4">
    <div class="card-header">
        <h5 class="mb-0">General</h5>
    </div>
    <div class="card-body">
        <form method="POST" action="/projects/<?= e($project['id']) ?>/update">
            <?= \App\Core\CSRF::field() ?>

            <div class="form-group">
                <label for="name">Project Name <span class="text-danger">*</span></label>
                <input type="text" class="form-control" id="name" name="name"
                       required maxlength="255"
                       value="<?= e($project['name']) ?>">
            </div>

            <div class="form-group">
                <label for="description">Description</label>
                <textarea class="form-control" id="description" name="description"
                          rows="4" maxlength="2000"><?= e($project['description'] ?? '') ?></textarea>
            </div>

            <button type="submit" class="btn btn-primary">
                Save Changes
            </button>
        </form>
    </div>
</div>

<!-- Danger Zone -->
<div class="card border-danger">
    <div class="card-header bg-danger text-white">
        <h5 class="mb-0">Danger Zone</h5>
    </div>
    <div class="card-body">
        <h6>Delete this project</h6>
        <p class="text-muted mb-3">
            Once deleted, the project and all its files will be retained for
            <strong><?= e((string)($retentionDays ?? 30)) ?> days</strong> before being permanently removed. During this period,
            you can restore it from the Projects dashboard.
        </p>
        <form method="POST" action="/projects/<?= e($project['id']) ?>/delete"
              data-confirm="Are you sure you want to delete '<?= e($project['name']) ?>'? This action will soft-delete the project. It will be permanently removed after <?= e((string)($retentionDays ?? 30)) ?> days.">
            <?= \App\Core\CSRF::field() ?>
            <button type="submit" class="btn btn-danger">
                Delete Project
            </button>
        </form>
    </div>
</div>
