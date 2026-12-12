<?php
/**
 * Collaborators Management Template
 *
 * @var array       $project
 * @var array       $members
 * @var array       $invitations
 * @var string      $userRole
 * @var bool        $isOwner
 * @var string|null $newInviteLink
 */
$pid = (int)$project['id'];
$canSeeEmails = in_array($userRole, ['owner', 'editor'], true);
?>

<?php projectNav($project, $userRole, 'collaborators'); ?>

<?php if ($isOwner && !empty($newInviteLink)): ?>
<div class="alert alert-info alert-permanent mb-4" role="status">
    <strong>Invitation link (shown once):</strong>
    <p class="small mb-2">Copy this link and send it to the person you invited. Only a hash of it is stored, so it cannot be shown again - if it is lost, use "New link" below.</p>
    <div class="input-group input-group-sm">
        <label for="newInviteLinkInput" class="sr-only">Invitation link</label>
        <input type="text" class="form-control" id="newInviteLinkInput" value="<?= e($newInviteLink) ?>" readonly>
        <div class="input-group-append">
            <button class="btn btn-outline-primary btn-copy-invite" type="button" data-target="#newInviteLinkInput">
                Copy Link
            </button>
        </div>
    </div>
</div>
<?php endif; ?>

<div class="row">
    <!-- Members Column -->
    <div class="<?= $isOwner ? 'col-lg-7' : 'col-12' ?>">
        <div class="card mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span class="h6 mb-0">Project Members (<?= count($members) ?>)</span>
            </div>
            <div class="card-body p-0">
                <?php foreach ($members as $member): ?>
                    <div class="collaborator-row">
                        <div class="collaborator-info">
                            <div>
                                <div class="collaborator-name">
                                    <?= e($member['name']) ?>
                                    <?php if ((int)$member['user_id'] === (int)\App\Core\Auth::id()): ?>
                                        <span class="text-muted small font-weight-normal">(You)</span>
                                    <?php endif; ?>
                                </div>
                                <?php if ($canSeeEmails): ?>
                                    <div class="collaborator-email"><?= e($member['email']) ?></div>
                                <?php endif; ?>
                            </div>
                        </div>

                        <div class="d-flex align-items-center">
                            <?php if ($isOwner && $member['role'] !== 'owner'): ?>
                                <form method="post" action="/projects/<?= $pid ?>/collaborators/<?= e($member['id']) ?>/role" class="mr-2 d-flex align-items-center">
                                    <?= \App\Core\CSRF::field() ?>
                                    <label for="role-<?= e($member['id']) ?>" class="sr-only">Role for <?= e($member['name']) ?></label>
                                    <select id="role-<?= e($member['id']) ?>" name="role" class="custom-select custom-select-sm role-select">
                                        <option value="editor" <?= $member['role'] === 'editor' ? 'selected' : '' ?>>Editor</option>
                                        <option value="viewer" <?= $member['role'] === 'viewer' ? 'selected' : '' ?>>Viewer</option>
                                    </select>
                                    <button type="submit" class="btn btn-sm btn-primary ml-1 js-role-save">Save</button>
                                </form>

                                <form method="post" action="/projects/<?= $pid ?>/collaborators/<?= e($member['id']) ?>/remove">
                                    <?= \App\Core\CSRF::field() ?>
                                    <button type="submit" class="btn btn-outline-danger btn-sm-action"
                                            aria-label="Remove <?= e($member['name']) ?>"
                                            data-confirm="Remove <?= e($member['name']) ?> from this project? They lose access immediately.">
                                        Remove
                                    </button>
                                </form>
                            <?php else: ?>
                                <span class="badge badge-<?= $member['role'] === 'owner' ? 'primary' : ($member['role'] === 'editor' ? 'success' : 'secondary') ?> badge-role text-uppercase"
                                      title="<?= e(roleDescription($member['role'])) ?>">
                                    <?= e($member['role']) ?>
                                </span>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="card mb-4">
            <div class="card-header"><span class="h6 mb-0">What each role can do</span></div>
            <ul class="list-group list-group-flush small">
                <?php foreach (['owner', 'editor', 'viewer'] as $role): ?>
                    <li class="list-group-item"><strong class="text-capitalize"><?= e($role) ?>:</strong> <?= e(roleDescription($role)) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    </div>

    <!-- Owner Controls: Invite & Pending Invitations -->
    <?php if ($isOwner): ?>
    <div class="col-lg-5">
        <div class="card mb-4">
            <div class="card-header">
                <span class="h6 mb-0">Invite a Collaborator</span>
            </div>
            <div class="card-body">
                <form method="post" action="/projects/<?= $pid ?>/collaborators/invite">
                    <?= \App\Core\CSRF::field() ?>

                    <div class="form-group">
                        <label for="invite_email">Email address</label>
                        <input type="email" class="form-control" id="invite_email" name="email"
                               placeholder="colleague@example.com" required autocomplete="off">
                        <small class="form-text text-muted">They do not need an account yet - the invitation link lets them create one with this address.</small>
                    </div>

                    <div class="form-group">
                        <label for="invite_role">Role</label>
                        <select class="custom-select" id="invite_role" name="role">
                            <option value="editor" selected>Editor - upload, replace, restore, checkpoints</option>
                            <option value="viewer">Viewer - browse, preview, download</option>
                        </select>
                    </div>

                    <button type="submit" class="btn btn-primary btn-block">
                        Create Invitation Link
                    </button>
                </form>
            </div>
        </div>

        <div class="card">
            <div class="card-header">
                <span class="h6 mb-0">Pending Invitations (<?= count($invitations) ?>)</span>
            </div>
            <div class="card-body p-0">
                <?php if (empty($invitations)): ?>
                    <div class="p-3 text-center text-muted small">
                        No pending invitations.
                    </div>
                <?php else: ?>
                    <ul class="list-group list-group-flush">
                        <?php foreach ($invitations as $inv): ?>
                            <li class="list-group-item">
                                <div class="d-flex justify-content-between align-items-start">
                                    <div>
                                        <strong class="small"><?= e($inv['email']) ?></strong>
                                        <span class="badge badge-<?= $inv['role'] === 'editor' ? 'success' : 'secondary' ?> badge-role text-uppercase ml-1">
                                            <?= e($inv['role']) ?>
                                        </span>
                                        <?php if (!empty($inv['is_expired'])): ?>
                                            <span class="badge badge-warning ml-1">Expired</span>
                                        <?php endif; ?>
                                        <div class="text-muted small">
                                            Sent <?= timeAgo($inv['created_at']) ?> &bull;
                                            <?= !empty($inv['is_expired']) ? 'expired' : 'expires' ?> <?= formatDate($inv['expires_at']) ?>
                                            &bull; <?= !empty($inv['has_account']) ? 'has an account' : 'no account yet' ?>
                                        </div>
                                    </div>
                                </div>
                                <div class="mt-2">
                                    <form method="post" action="/projects/<?= $pid ?>/collaborators/invitations/<?= e($inv['id']) ?>/regenerate" class="d-inline">
                                        <?= \App\Core\CSRF::field() ?>
                                        <button type="submit" class="btn btn-outline-primary btn-sm-action"
                                                data-confirm="Create a new link for <?= e($inv['email']) ?>? The old link will stop working.">
                                            New link
                                        </button>
                                    </form>
                                    <form method="post" action="/projects/<?= $pid ?>/collaborators/invitations/<?= e($inv['id']) ?>/revoke" class="d-inline">
                                        <?= \App\Core\CSRF::field() ?>
                                        <button type="submit" class="btn btn-outline-danger btn-sm-action"
                                                data-confirm="Revoke invitation for <?= e($inv['email']) ?>?">
                                            Revoke
                                        </button>
                                    </form>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php endif; ?>
</div>
