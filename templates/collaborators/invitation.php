<?php
/**
 * Invitation Page
 *
 * @var array       $invitation
 * @var bool        $emailMismatch
 * @var string|null $currentEmail
 * @var bool        $guest      Visitor is not signed in
 * @var bool        $hasAccount Whether an account exists for the invited email (guest only)
 */
$guest = !empty($guest);
?>

<div class="row justify-content-center mt-4">
    <div class="col-md-7 col-lg-6">
        <div class="card auth-card shadow-sm">
            <div class="card-header text-center bg-white border-bottom-0 pt-4 pb-0">
                <h4 class="mt-2 font-weight-bold">Project Invitation</h4>
            </div>
            <div class="card-body p-4 text-center">
                <p class="lead mb-2">
                    <strong><?= e($invitation['inviter_name']) ?></strong> has invited you to collaborate on:
                </p>

                <div class="p-3 bg-light rounded border mb-3 text-left">
                    <h5 class="mb-1 text-primary"><?= e($invitation['project_name']) ?></h5>
                    <?php if (!empty($invitation['project_description'])): ?>
                        <p class="text-muted small mb-2"><?= e($invitation['project_description']) ?></p>
                    <?php endif; ?>
                    <div class="small">
                        <strong>Role:</strong>
                        <span class="badge badge-<?= $invitation['role'] === 'editor' ? 'success' : 'secondary' ?> badge-role text-uppercase">
                            <?= e($invitation['role']) ?>
                        </span>
                        <span class="text-muted ml-2"><?= e(roleDescription($invitation['role'])) ?></span>
                    </div>
                    <div class="small text-muted mt-1">
                        Sent to <code><?= e($invitation['email']) ?></code> &bull; expires <?= formatDate($invitation['expires_at']) ?>
                    </div>
                </div>

                <?php if ($guest): ?>
                    <p class="small text-muted mb-3">
                        To accept, sign in with <strong><?= e($invitation['email']) ?></strong><?= $hasAccount ? '' : ' - or create an account with that address first' ?>.
                        You will come back to this page afterwards.
                    </p>
                    <div class="d-flex justify-content-center flex-wrap">
                        <?php if ($hasAccount): ?>
                            <a href="/login" class="btn btn-primary px-4 mx-1 mb-2">Sign in to accept</a>
                            <a href="/register" class="btn btn-outline-secondary px-3 mx-1 mb-2">Create account</a>
                        <?php else: ?>
                            <a href="/register" class="btn btn-primary px-4 mx-1 mb-2">Create account to accept</a>
                            <a href="/login" class="btn btn-outline-secondary px-3 mx-1 mb-2">I already have an account</a>
                        <?php endif; ?>
                    </div>
                <?php elseif ($emailMismatch): ?>
                    <div class="alert alert-warning alert-permanent text-left mb-4">
                        <h6 class="alert-heading font-weight-bold">Email Mismatch</h6>
                        <p class="small mb-2">
                            This invitation was issued specifically to <code><?= e($invitation['email']) ?></code>, but you are currently signed in as <code><?= e($currentEmail) ?></code>.
                        </p>
                        <p class="small mb-0">
                            Please sign out and log in with the invited email address to accept this invitation.
                        </p>
                    </div>

                    <form method="post" action="/logout" class="d-inline">
                        <?= \App\Core\CSRF::field() ?>
                        <button type="submit" class="btn btn-outline-secondary">Sign Out & Switch Account</button>
                    </form>
                <?php else: ?>
                    <p class="text-muted small mb-4">
                        By accepting, this project will appear on your Projects dashboard.
                    </p>

                    <div class="d-flex justify-content-center">
                        <form method="post" action="/invitations/<?= e($invitation['token_raw'] ?? '') ?>/accept" class="mr-2">
                            <?= \App\Core\CSRF::field() ?>
                            <button type="submit" class="btn btn-primary px-4">
                                Accept Invitation
                            </button>
                        </form>

                        <form method="post" action="/invitations/<?= e($invitation['token_raw'] ?? '') ?>/decline">
                            <?= \App\Core\CSRF::field() ?>
                            <button type="submit" class="btn btn-outline-secondary px-3" data-confirm="Decline this project invitation?">
                                Decline
                            </button>
                        </form>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>
