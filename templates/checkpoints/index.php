<?php
/**
 * Checkpoints List Template
 *
 * @var array  $project
 * @var string $userRole
 * @var array  $checkpoints
 */
$pid = (int)$project['id'];
$canCreate = in_array($userRole, ['editor', 'owner'], true);
?>

<?php projectNav($project, $userRole, 'checkpoints'); ?>

<div class="row">
    <div class="<?= $canCreate ? 'col-lg-8' : 'col-12' ?>">
        <div class="card mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span class="h6 mb-0">Checkpoints (<?= count($checkpoints) ?>)</span>
                <small class="text-muted">A checkpoint remembers which version every file was at.</small>
            </div>

            <?php if (empty($checkpoints)): ?>
                <div class="empty-state">
                    <h5>No checkpoints yet</h5>
                    <p class="text-muted mb-0">
                        Save a checkpoint at important moments - "Initial setup", "Sent to client", "Final submission" -
                        so you can see or bring back exactly how the project looked.
                    </p>
                </div>
            <?php else: ?>
                <?php foreach ($checkpoints as $cp): ?>
                    <div class="list-row">
                        <div class="mr-3">
                            <a href="/projects/<?= $pid ?>/checkpoints/<?= e($cp['id']) ?>"><strong><?= e($cp['title']) ?></strong></a>
                            <?php if ((int)$cp['is_automatic'] === 1): ?>
                                <span class="badge badge-light border ml-1" title="Saved automatically before a restore">automatic</span>
                            <?php endif; ?>
                            <?php if (!empty($cp['description'])): ?>
                                <div class="text-muted small"><?= e(mb_strlen($cp['description']) > 140 ? mb_substr($cp['description'], 0, 140) . '...' : $cp['description']) ?></div>
                            <?php endif; ?>
                            <div class="text-muted small">
                                <?= (int)$cp['file_count'] ?> file<?= (int)$cp['file_count'] === 1 ? '' : 's' ?>,
                                <?= formatFileSize((int)$cp['total_bytes']) ?> &bull;
                                saved <span title="<?= e(formatDate($cp['created_at'])) ?>"><?= timeAgo($cp['created_at']) ?></span>
                                <?php if (!empty($cp['creator_name'])): ?>by <?= e($cp['creator_name']) ?><?php endif; ?>
                                <?php if ((int)$cp['available_count'] < (int)$cp['file_count']): ?>
                                    &bull; <span class="text-warning"><?= (int)$cp['file_count'] - (int)$cp['available_count'] ?> file(s) since deleted permanently</span>
                                <?php endif; ?>
                            </div>
                        </div>
                        <a href="/projects/<?= $pid ?>/checkpoints/<?= e($cp['id']) ?>" class="btn btn-sm btn-outline-secondary">Open</a>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($canCreate): ?>
    <div class="col-lg-4">
        <div class="card mb-4">
            <div class="card-header"><span class="h6 mb-0">Save a checkpoint</span></div>
            <div class="card-body">
                <form method="post" action="/projects/<?= $pid ?>/checkpoints">
                    <?= \App\Core\CSRF::field() ?>
                    <div class="form-group">
                        <label for="cp_title">Title</label>
                        <input type="text" id="cp_title" name="title" class="form-control" maxlength="150" required
                               placeholder="e.g. Authentication completed">
                    </div>
                    <div class="form-group">
                        <label for="cp_description">Description <span class="text-muted small">(optional)</span></label>
                        <textarea id="cp_description" name="description" class="form-control" rows="3" maxlength="2000"
                                  placeholder="What state is the project in?"></textarea>
                    </div>
                    <button type="submit" class="btn btn-primary btn-block">Save checkpoint</button>
                    <small class="form-text text-muted">Captures the current version of every file. It uses almost no extra space.</small>
                </form>
            </div>
        </div>
    </div>
    <?php endif; ?>
</div>
