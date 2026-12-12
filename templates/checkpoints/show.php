<?php
/**
 * Checkpoint Detail Template
 *
 * @var array  $project
 * @var string $userRole
 * @var array  $checkpoint
 * @var array  $files
 * @var array  $counts      unchanged | changed | trashed | moved
 * @var array  $addedSince  Live files not in this checkpoint
 * @var int    $missing     Files deleted permanently since
 */
$pid = (int)$project['id'];
$cid = (int)$checkpoint['id'];
$isOwner = ($userRole === 'owner');
$statusLabels = [
    'unchanged' => ['Same as now', 'badge-light border'],
    'changed'   => ['Changed since', 'badge-info'],
    'trashed'   => ['In Trash now', 'badge-warning'],
];
?>

<?php projectNav($project, $userRole, 'checkpoints'); ?>

<nav aria-label="breadcrumb">
    <ol class="breadcrumb">
        <li class="breadcrumb-item"><a href="/projects/<?= $pid ?>/checkpoints">Checkpoints</a></li>
        <li class="breadcrumb-item active" aria-current="page"><?= e($checkpoint['title']) ?></li>
    </ol>
</nav>

<div class="card mb-4">
    <div class="card-body d-flex justify-content-between align-items-start flex-wrap">
        <div class="mr-3">
            <h4 class="mb-1"><?= e($checkpoint['title']) ?>
                <?php if ((int)$checkpoint['is_automatic'] === 1): ?><span class="badge badge-light border align-middle">automatic</span><?php endif; ?>
            </h4>
            <?php if (!empty($checkpoint['description'])): ?>
                <p class="mb-1"><?= nl2br(e($checkpoint['description'])) ?></p>
            <?php endif; ?>
            <div class="text-muted small">
                Saved <?= formatDate($checkpoint['created_at']) ?>
                <?php if (!empty($checkpoint['creator_name'])): ?>by <?= e($checkpoint['creator_name']) ?><?php endif; ?>
                &bull; <?= (int)$checkpoint['file_count'] ?> file(s), <?= formatFileSize((int)$checkpoint['total_bytes']) ?>
            </div>
            <div class="small mt-2">
                <?= (int)$counts['unchanged'] ?> unchanged &bull;
                <?= (int)$counts['changed'] ?> changed since &bull;
                <?= (int)$counts['trashed'] ?> in Trash &bull;
                <?= (int)$counts['moved'] ?> moved or renamed &bull;
                <?= count($addedSince) ?> added since
                <?php if ($missing > 0): ?>&bull; <span class="text-warning"><?= (int)$missing ?> deleted permanently</span><?php endif; ?>
            </div>
        </div>
        <div class="btn-group mt-2 mt-md-0">
            <a href="/projects/<?= $pid ?>/checkpoints/<?= $cid ?>/download" class="btn btn-sm btn-outline-dark">Download as ZIP</a>
        </div>
    </div>
</div>

<?php if ($isOwner): ?>
<div class="card mb-4 border-warning">
    <div class="card-header bg-light"><span class="h6 mb-0">Restore this checkpoint</span></div>
    <div class="card-body">
        <p class="small mb-2">
            Every file goes back to the version it had in this checkpoint. Nothing is deleted:
            restored content is added as a <strong>new version</strong>, files in Trash are brought back, and a checkpoint of the
            current state is saved automatically first, so you can undo the restore.
        </p>
        <form method="post" action="/projects/<?= $pid ?>/checkpoints/<?= $cid ?>/restore">
            <?= \App\Core\CSRF::field() ?>
            <?php if (!empty($addedSince)): ?>
                <div class="custom-control custom-checkbox mb-2">
                    <input type="checkbox" class="custom-control-input" id="trash_added" name="trash_added" value="1">
                    <label class="custom-control-label small" for="trash_added">
                        Also move the <?= count($addedSince) ?> file(s) added since this checkpoint to Trash (they can be restored from Trash).
                    </label>
                </div>
            <?php endif; ?>
            <button type="submit" class="btn btn-warning btn-sm"
                    data-confirm="Restore the project to '<?= e($checkpoint['title']) ?>'? A checkpoint of the current state will be saved first.">
                Restore checkpoint
            </button>
        </form>
    </div>
</div>
<?php endif; ?>

<div class="card mb-4">
    <div class="card-header"><span class="h6 mb-0">Files in this checkpoint</span></div>
    <?php if (empty($files)): ?>
        <div class="p-3 text-muted small">No files from this checkpoint are still available.</div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-sm mb-0 small">
                <thead>
                    <tr>
                        <th scope="col">File (at checkpoint)</th>
                        <th scope="col">Version</th>
                        <th scope="col">Size</th>
                        <th scope="col">Now</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($files as $f): ?>
                        <?php $label = $statusLabels[$f['status']]; ?>
                        <tr>
                            <td>
                                <?= e(($f['folder_path'] !== '' ? $f['folder_path'] . '/' : '') . $f['filename']) ?>
                                <?php if (!empty($f['note'])): ?><div class="version-note">"<?= e($f['note']) ?>"</div><?php endif; ?>
                            </td>
                            <td>
                                <?php if ($f['status'] !== 'trashed'): ?>
                                    <a href="/projects/<?= $pid ?>/files/<?= e($f['file_id']) ?>/versions/<?= e($f['version_id']) ?>/download">v<?= e($f['version_number']) ?></a>
                                <?php else: ?>
                                    v<?= e($f['version_number']) ?>
                                <?php endif; ?>
                            </td>
                            <td><?= formatFileSize((int)$f['file_size']) ?></td>
                            <td>
                                <span class="badge <?= $label[1] ?>"><?= e($label[0]) ?></span>
                                <?php if ($f['status'] === 'changed'): ?>
                                    <span class="text-muted">(now v<?= e($f['current_version_number']) ?>)</span>
                                <?php endif; ?>
                                <?php if ((int)$f['moved'] === 1): ?>
                                    <span class="text-muted">now at <?= e(($f['current_folder_path'] !== '' ? $f['current_folder_path'] . '/' : '') . $f['current_filename']) ?></span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php if ($isOwner): ?>
    <form method="post" action="/projects/<?= $pid ?>/checkpoints/<?= $cid ?>/delete" class="text-right">
        <?= \App\Core\CSRF::field() ?>
        <button type="submit" class="btn btn-link btn-sm text-danger"
                data-confirm="Delete the checkpoint '<?= e($checkpoint['title']) ?>'? Files and their versions are not affected.">
            Delete this checkpoint
        </button>
    </form>
<?php endif; ?>
