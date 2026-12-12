<div class="d-flex justify-content-between align-items-center mb-4">
    <h2 class="mb-0">Your Projects</h2>
    <a href="/projects/create" class="btn btn-primary">
        + New Project
    </a>
</div>

<?php if (empty($projects)): ?>
    <div class="text-center py-5">
        <h5 class="text-muted">No projects yet</h5>
        <p class="text-muted">Create your first project to get started.</p>
        <a href="/projects/create" class="btn btn-primary mt-2">
            + Create Project
        </a>
    </div>
<?php else: ?>
    <div class="row">
        <?php foreach ($projects as $project): ?>
            <div class="col-md-6 col-lg-4 mb-4">
                <div class="card project-card h-100">
                    <div class="card-body d-flex flex-column">
                        <div class="d-flex justify-content-between align-items-start mb-2">
                            <h5 class="card-title mb-0">
                                <a href="/projects/<?= e($project['id']) ?>/files" class="text-dark">
                                    <?= e($project['name']) ?>
                                </a>
                            </h5>
                            <?php if ($project['role'] === 'owner'): ?>
                                <div class="dropdown ml-2">
                                    <button class="btn btn-sm btn-link text-muted p-0" type="button"
                                            data-toggle="dropdown" aria-haspopup="true" aria-expanded="false" aria-label="Project options">
                                        Options
                                    </button>
                                    <div class="dropdown-menu dropdown-menu-right">
                                        <a class="dropdown-item" href="/projects/<?= e($project['id']) ?>/settings">
                                            Settings
                                        </a>
                                        <div class="dropdown-divider"></div>
                                        <form method="POST" action="/projects/<?= e($project['id']) ?>/delete"
                                              data-confirm="Are you sure you want to delete this project? It will be permanently removed after <?= e((string)($retentionDays ?? 30)) ?> days.">
                                            <?= \App\Core\CSRF::field() ?>
                                            <button type="submit" class="dropdown-item text-danger">
                                                Delete
                                            </button>
                                        </form>
                                    </div>
                                </div>
                            <?php endif; ?>
                        </div>

                        <?php if (!empty($project['description'])): ?>
                            <p class="card-text text-muted small flex-grow-1">
                                <?= e(mb_strlen($project['description']) > 120
                                    ? mb_substr($project['description'], 0, 120) . '...'
                                    : $project['description']) ?>
                            </p>
                        <?php else: ?>
                            <p class="card-text text-muted small font-italic flex-grow-1">No description</p>
                        <?php endif; ?>

                        <div class="mt-auto pt-2 d-flex justify-content-between align-items-center">
                            <div>
                                <?php if ($project['role'] === 'owner'): ?>
                                    <span class="badge badge-primary">Owner</span>
                                <?php elseif ($project['role'] === 'editor'): ?>
                                    <span class="badge badge-info">Editor</span>
                                <?php elseif ($project['role'] === 'viewer'): ?>
                                    <span class="badge badge-secondary">Viewer</span>
                                <?php endif; ?>

                                <span class="text-muted small ml-2">
                                    <?= e($project['member_count']) ?> member<?= (int)$project['member_count'] === 1 ? '' : 's' ?>
                                </span>
                            </div>
                            <small class="text-muted" title="<?= e($project['updated_at']) ?>">
                                <?= timeAgo($project['updated_at']) ?>
                            </small>
                        </div>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php if (!empty($deletedProjects)): ?>
    <div class="card mt-4">
        <div class="card-header d-flex justify-content-between align-items-center">
            <span class="h6 mb-0">Recently Deleted Projects</span>
            <small class="text-muted">Recoverable within <?= e((string)($retentionDays ?? 30)) ?> days</small>
        </div>
        <ul class="list-group list-group-flush">
            <?php foreach ($deletedProjects as $delProj): ?>
                <li class="list-group-item d-flex justify-content-between align-items-center">
                    <div>
                        <strong><?= e($delProj['name']) ?></strong>
                        <div class="text-muted small">
                            Deleted <?= timeAgo($delProj['deleted_at']) ?> (<?= formatDate($delProj['deleted_at']) ?>)
                        </div>
                    </div>
                    <form method="POST" action="/projects/<?= e($delProj['id']) ?>/restore" class="mb-0">
                        <?= \App\Core\CSRF::field() ?>
                        <button type="submit" class="btn btn-sm btn-outline-primary">
                            Restore
                        </button>
                    </form>
                </li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>
