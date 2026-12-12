<?php
/**
 * Project Activity Timeline Template
 *
 * @var array    $project
 * @var array    $events
 * @var string   $userRole
 * @var array    $storageUsage
 * @var array    $filters
 * @var string   $filter
 * @var int      $beforeId
 * @var int|null $nextBefore
 */
$pid = (int)$project['id'];
?>

<?php projectNav($project, $userRole, 'activity', $storageUsage); ?>

<div class="card">
    <div class="card-header d-flex justify-content-between align-items-center flex-wrap">
        <span class="h6 mb-0">Project Activity</span>
        <nav aria-label="Filter activity">
            <ul class="nav nav-pills nav-sm small">
                <?php foreach ($filters as $key => $option): ?>
                    <li class="nav-item">
                        <a class="nav-link py-1 px-2<?= $filter === $key ? ' active' : '' ?>"
                           href="/projects/<?= $pid ?>/activity<?= $key !== '' ? '?type=' . urlencode($key) : '' ?>"
                           <?= $filter === $key ? 'aria-current="page"' : '' ?>><?= e($option[0]) ?></a>
                    </li>
                <?php endforeach; ?>
            </ul>
        </nav>
    </div>

    <?php if (empty($events)): ?>
        <div class="empty-state">
            <h5>No activity<?= $filter !== '' ? ' of this type' : '' ?> yet</h5>
            <p class="text-muted mb-0">Uploads, restores, checkpoints and membership changes appear here.</p>
        </div>
    <?php else: ?>
        <ul class="list-group list-group-flush">
            <?php foreach ($events as $event): ?>
                <li class="list-group-item d-flex justify-content-between align-items-start">
                    <div class="mr-3"><?= \App\Helpers\ActivityPresenter::describe($event, $pid) ?></div>
                    <small class="text-muted text-nowrap" title="<?= e(formatDate($event['created_at'])) ?>">
                        <?= timeAgo($event['created_at']) ?>
                    </small>
                </li>
            <?php endforeach; ?>
        </ul>
        <div class="card-footer d-flex justify-content-between small">
            <?php if ($beforeId > 0): ?>
                <a href="/projects/<?= $pid ?>/activity<?= $filter !== '' ? '?type=' . urlencode($filter) : '' ?>">Newest</a>
            <?php else: ?>
                <span></span>
            <?php endif; ?>
            <?php if ($nextBefore !== null): ?>
                <a href="/projects/<?= $pid ?>/activity?<?= $filter !== '' ? 'type=' . urlencode($filter) . '&amp;' : '' ?>before=<?= (int)$nextBefore ?>">Older</a>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>
