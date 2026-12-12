<?php
/**
 * Trash Template
 *
 * @var array  $project
 * @var string $userRole
 * @var array  $items
 * @var int    $retentionDays 0 = kept until deleted permanently
 */
$pid = (int)$project['id'];
$isOwner = ($userRole === 'owner');
?>

<?php projectNav($project, $userRole, 'trash'); ?>

<div class="card">
    <div class="card-header d-flex justify-content-between align-items-center flex-wrap">
        <span class="h6 mb-0">Trash (<?= count($items) ?>)</span>
        <small class="text-muted">
            Deleted items keep their full version history.
            <?php if ($retentionDays > 0): ?>
                They are removed automatically <?= (int)$retentionDays ?> days after deletion.
            <?php else: ?>
                They stay here until the owner deletes them permanently.
            <?php endif; ?>
        </small>
    </div>

    <?php if (empty($items)): ?>
        <div class="empty-state">
            <h5>Trash is empty</h5>
            <p class="text-muted mb-0">Files and folders you delete appear here and can be restored.</p>
        </div>
    <?php else: ?>
        <?php foreach ($items as $item): ?>
            <?php
                $fullPath = ($item['folder_path'] !== '' ? $item['folder_path'] . '/' : '') . $item['filename'];
                $contained = (int)$item['contained_count'];
            ?>
            <div class="list-row">
                <div class="mr-3">
                    <div>
                        <strong><?= e($item['filename']) ?><?= $item['is_folder'] ? '/' : '' ?></strong>
                        <?php if ($item['folder_path'] !== ''): ?>
                            <span class="text-muted small">from <?= e($item['folder_path']) ?></span>
                        <?php endif; ?>
                    </div>
                    <div class="text-muted small">
                        Deleted <span title="<?= e(formatDate($item['deleted_at'])) ?>"><?= timeAgo($item['deleted_at']) ?></span>
                        <?php if (!empty($item['deleted_by_name'])): ?>by <?= e($item['deleted_by_name']) ?><?php endif; ?>
                        &bull; <?= formatFileSize((int)$item['total_bytes']) ?>
                        <?php if ($item['is_folder'] && $contained > 0): ?>
                            &bull; contains <?= $contained ?> item<?= $contained === 1 ? '' : 's' ?>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="btn-group">
                    <form method="post" action="/projects/<?= $pid ?>/trash/<?= e($item['id']) ?>/restore" class="d-inline">
                        <?= \App\Core\CSRF::field() ?>
                        <button type="submit" class="btn btn-sm btn-outline-primary" aria-label="Restore <?= e($fullPath) ?>">Restore</button>
                    </form>
                    <?php if ($isOwner): ?>
                        <form method="post" action="/projects/<?= $pid ?>/trash/<?= e($item['id']) ?>/purge" class="d-inline ml-1">
                            <?= \App\Core\CSRF::field() ?>
                            <input type="hidden" name="confirm" value="delete">
                            <button type="submit" class="btn btn-sm btn-outline-danger"
                                    aria-label="Delete <?= e($fullPath) ?> permanently"
                                    data-confirm="Permanently delete '<?= e($fullPath) ?>'<?= $item['is_folder'] ? ' and everything inside it' : '' ?>, including ALL of its versions? This cannot be undone.">
                                Delete permanently
                            </button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
</div>
