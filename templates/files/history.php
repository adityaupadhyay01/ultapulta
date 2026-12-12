<?php
/**
 * File Version History Template
 *
 * @var array  $project
 * @var array  $file
 * @var array  $versions
 * @var array  $breadcrumbs
 * @var string $userRole
 */
$isEditorOrOwner = in_array($userRole, ['editor', 'owner'], true);
$currentVersionId = (int)$file['current_version_id'];
$pid = (int)$project['id'];
$fid = (int)$file['id'];
?>

<?php projectNav($project, $userRole, 'files'); ?>

<!-- Breadcrumbs -->
<nav aria-label="breadcrumb">
    <ol class="breadcrumb">
        <li class="breadcrumb-item"><a href="/projects/<?= $pid ?>/files">root</a></li>
        <?php foreach ($breadcrumbs as $crumb): ?>
            <li class="breadcrumb-item">
                <a href="/projects/<?= $pid ?>/files?path=<?= urlencode($crumb['path']) ?>"><?= e($crumb['name']) ?></a>
            </li>
        <?php endforeach; ?>
        <li class="breadcrumb-item">
            <a href="/projects/<?= $pid ?>/files/<?= $fid ?>/preview"><?= e($file['filename']) ?></a>
        </li>
        <li class="breadcrumb-item active" aria-current="page">History</li>
    </ol>
</nav>

<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        <div>
            <h5 class="mb-0">Version History: <?= e($file['filename']) ?></h5>
            <small class="text-muted"><?= count($versions) ?> version<?= count($versions) === 1 ? '' : 's' ?> recorded. Restoring never deletes history: it adds a new version.</small>
        </div>
        <a href="/projects/<?= $pid ?>/files/<?= $fid ?>/preview" class="btn btn-sm btn-outline-secondary">
            Back to preview
        </a>
    </div>

    <div class="version-list">
        <?php foreach ($versions as $v): ?>
            <?php $isCurrent = ((int)$v['id'] === $currentVersionId); ?>
            <div class="version-item <?= $isCurrent ? 'current' : '' ?>">
                <div class="version-info">
                    <div class="d-flex align-items-center flex-wrap">
                        <span class="version-number mr-2">Version <?= e($v['version_number']) ?></span>
                        <?php if ($isCurrent): ?>
                            <span class="badge badge-primary mr-2">Current</span>
                        <?php endif; ?>
                        <?php if (!empty($v['restored_from_version_number'])): ?>
                            <span class="badge badge-light border mr-2">Restored from v<?= e($v['restored_from_version_number']) ?></span>
                        <?php endif; ?>
                    </div>
                    <?php if (!empty($v['note'])): ?>
                        <div class="version-note">"<?= e($v['note']) ?>"</div>
                    <?php endif; ?>
                    <div class="version-meta">
                        By <strong><?= e($v['uploader_name']) ?></strong> &bull;
                        <span title="<?= e(formatDate($v['created_at'])) ?>"><?= timeAgo($v['created_at']) ?></span> &bull;
                        <?= formatFileSize((int)$v['file_size']) ?> &bull;
                        SHA-256: <code title="<?= e($v['sha256_hash']) ?>"><?= e(substr($v['sha256_hash'], 0, 16)) ?>...</code>
                        <?php if ($v['original_filename'] !== $file['filename']): ?>
                            &bull; uploaded as <code><?= e($v['original_filename']) ?></code>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="btn-group">
                    <a href="/projects/<?= $pid ?>/files/<?= $fid ?>/versions/<?= e($v['id']) ?>/download"
                       class="btn btn-sm btn-outline-secondary" aria-label="Download version <?= e($v['version_number']) ?>">
                        Download
                    </a>
                    <?php if ($isEditorOrOwner && !$isCurrent): ?>
                        <form method="post" action="/projects/<?= $pid ?>/files/<?= $fid ?>/restore/<?= e($v['id']) ?>" class="d-inline">
                            <?= \App\Core\CSRF::field() ?>
                            <button type="submit"
                                    class="btn btn-sm btn-outline-warning"
                                    data-confirm="Make version <?= e($v['version_number']) ?> the current content? This adds a new version; nothing is deleted.">
                                Restore as Current
                            </button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
</div>
