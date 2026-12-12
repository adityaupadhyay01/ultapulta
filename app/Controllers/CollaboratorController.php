<?php

namespace App\Controllers;

use App\Core\Access;
use App\Core\Auth;
use App\Core\CSRF;
use App\Core\Logger;
use App\Core\Session;
use App\Core\View;
use App\Middleware\RateLimiter;
use App\Models\AuditEvent;
use App\Models\Invitation;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\User;

/**
 * CollaboratorController manages project collaborators, roles, and invitation workflows.
 */
class CollaboratorController
{
    /**
     * Require authenticated access to an active project with an optional owner requirement.
     *
     * @param int  $projectId
     * @param bool $requireOwner
     * @return array [project, userRole]
     */
    private function requireProjectAccess($projectId, $requireOwner = false)
    {
        return Access::requireProject($projectId, $requireOwner ? 'owner' : 'viewer');
    }

    /**
     * View project collaborators and pending invitations.
     *
     * @param int $id Project ID
     * @return void
     */
    public function index($id)
    {
        list($project, $userRole) = $this->requireProjectAccess($id, false);

        $isOwner = ($userRole === 'owner');
        $members = ProjectMember::findByProject($id);
        $invitations = $isOwner ? Invitation::findByProject($id) : [];
        $newInviteLink = $isOwner ? Session::flash('new_invite_link') : null;

        View::render('collaborators/index', [
            'project'       => $project,
            'members'       => $members,
            'invitations'   => $invitations,
            'userRole'      => $userRole,
            'isOwner'       => $isOwner,
            'newInviteLink' => $newInviteLink,
            'pageTitle'     => $project['name'] . ' - Collaborators',
        ]);
    }

    /**
     * Send an invitation to a registered user by email.
     *
     * @param int $id Project ID
     * @return void
     */
    public function invite($id)
    {
        CSRF::validateOrFail();
        list($project, $userRole) = $this->requireProjectAccess($id, true);

        // Rate limiting check
        $maxAttempts = config('rate_limit.invite_attempts', 10);
        $windowSeconds = config('rate_limit.invite_window', 3600);

        if (!RateLimiter::check('invite', $maxAttempts, $windowSeconds)) {
            Logger::warning('security.invite_rate_limited', ['project_id' => (int)$id]);
            rateLimitedResponse('Too many invitation requests. Please try again later.', '/projects/' . $id . '/collaborators', $windowSeconds);
        }

        RateLimiter::hit('invite');

        $email = strtolower(trim($_POST['email'] ?? ''));
        $role = trim($_POST['role'] ?? 'viewer');

        if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            flash('error', 'Please provide a valid email address.');
            redirect('/projects/' . $id . '/collaborators');
        }

        if (!in_array($role, ['editor', 'viewer'], true)) {
            flash('error', 'Invalid role selection. Must be Editor or Viewer.');
            redirect('/projects/' . $id . '/collaborators');
        }

        // Check if inviting self
        $currentUser = Auth::user();
        if (strtolower($currentUser['email']) === $email) {
            flash('error', 'You cannot invite yourself as a collaborator.');
            redirect('/projects/' . $id . '/collaborators');
        }

        // The invitee does not need an account yet: the link lets them create one.
        // If they already have one and are a member, there is nothing to invite.
        $targetUser = User::findByEmail($email);
        if ($targetUser && ProjectMember::findByProjectAndUser($id, $targetUser['id'])) {
            flash('error', 'This user is already a collaborator on this project.');
            redirect('/projects/' . $id . '/collaborators');
        }

        // Check if active pending invitation exists
        if (Invitation::isPending($id, $email)) {
            flash('error', 'An active invitation has already been sent to this email address.');
            redirect('/projects/' . $id . '/collaborators');
        }

        // Create invitation (raw token is returned once; DB stores SHA-256 hash)
        $rawToken = Invitation::create($id, $email, $role, Auth::id());

        AuditEvent::log(
            Auth::id(),
            $id,
            'collaborator.invite',
            'invitation',
            null,
            ['email' => $email, 'role' => $role]
        );

        Session::set('new_invite_link', url('/invitations/' . $rawToken));
        flash('success', 'Invitation created for ' . $email . '. Copy the link below and send it to them'
            . ($targetUser ? '.' : ' - they do not have an account yet; the link lets them create one.'));
        redirect('/projects/' . $id . '/collaborators');
    }

    /**
     * Issue a new link for a pending or expired invitation (owner only).
     * The old link stops working immediately.
     *
     * @param int $id       Project ID
     * @param int $inviteId Invitation ID
     * @return void
     */
    public function regenerateInvitation($id, $inviteId)
    {
        CSRF::validateOrFail();
        list($project, $userRole) = $this->requireProjectAccess($id, true);

        $invitation = Invitation::findForProject($inviteId, $id);
        $rawToken = $invitation ? Invitation::regenerate($inviteId, $id) : null;
        if ($rawToken === null) {
            flash('error', 'That invitation is no longer pending.');
            redirect('/projects/' . $id . '/collaborators');
        }

        AuditEvent::log(Auth::id(), $id, 'collaborator.regenerate_invite', 'invitation', (int)$inviteId, ['email' => $invitation['email']]);

        Session::set('new_invite_link', url('/invitations/' . $rawToken));
        flash('success', 'New invitation link created for ' . $invitation['email'] . '. The previous link no longer works.');
        redirect('/projects/' . $id . '/collaborators');
    }

    /**
     * Revoke an active pending invitation (owner only).
     *
     * @param int $id       Project ID
     * @param int $inviteId Invitation ID
     * @return void
     */
    public function revokeInvitation($id, $inviteId)
    {
        CSRF::validateOrFail();
        list($project, $userRole) = $this->requireProjectAccess($id, true);

        $invitation = Invitation::findForProject($inviteId, $id);
        if (!$invitation) {
            flash('error', 'Invitation record not found.');
            redirect('/projects/' . $id . '/collaborators');
        }

        if (!Invitation::revoke($inviteId, $id)) {
            flash('error', 'Invitation is no longer pending.');
            redirect('/projects/' . $id . '/collaborators');
        }

        AuditEvent::log(
            Auth::id(),
            $id,
            'collaborator.revoke_invite',
            'invitation',
            (int)$inviteId,
            ['email' => $invitation['email']]
        );

        flash('success', 'Invitation for ' . $invitation['email'] . ' has been revoked.');
        redirect('/projects/' . $id . '/collaborators');
    }

    /**
     * Remove a collaborator from the project.
     *
     * @param int $id       Project ID
     * @param int $memberId Membership ID
     * @return void
     */
    public function remove($id, $memberId)
    {
        CSRF::validateOrFail();
        list($project, $userRole) = $this->requireProjectAccess($id, true);

        $member = ProjectMember::find($memberId);
        if (!$member || (int)$member['project_id'] !== (int)$id) {
            flash('error', 'Collaborator record not found.');
            redirect('/projects/' . $id . '/collaborators');
        }

        if ($member['role'] === 'owner') {
            flash('error', 'The project owner cannot be removed.');
            redirect('/projects/' . $id . '/collaborators');
        }

        ProjectMember::remove($memberId);

        AuditEvent::log(
            Auth::id(),
            $id,
            'collaborator.remove',
            'user',
            $member['user_id']
        );

        flash('success', 'Collaborator removed from project.');
        redirect('/projects/' . $id . '/collaborators');
    }

    /**
     * Update a collaborator's role (Editor/Viewer).
     *
     * @param int $id       Project ID
     * @param int $memberId Membership ID
     * @return void
     */
    public function updateRole($id, $memberId)
    {
        CSRF::validateOrFail();
        list($project, $userRole) = $this->requireProjectAccess($id, true);

        $member = ProjectMember::find($memberId);
        if (!$member || (int)$member['project_id'] !== (int)$id) {
            flash('error', 'Collaborator record not found.');
            redirect('/projects/' . $id . '/collaborators');
        }

        if ($member['role'] === 'owner') {
            flash('error', 'Cannot modify the owner role.');
            redirect('/projects/' . $id . '/collaborators');
        }

        $newRole = trim($_POST['role'] ?? '');
        if (!in_array($newRole, ['editor', 'viewer'], true)) {
            flash('error', 'Role must be either Editor or Viewer.');
            redirect('/projects/' . $id . '/collaborators');
        }

        ProjectMember::updateRole($memberId, $newRole);

        AuditEvent::log(
            Auth::id(),
            $id,
            'collaborator.role_change',
            'user',
            $member['user_id'],
            ['new_role' => $newRole]
        );

        flash('success', 'Role updated to ' . ucfirst($newRole) . '.');
        redirect('/projects/' . $id . '/collaborators');
    }

    /**
     * Show invitation landing page.
     *
     * @param string $token
     * @return void
     */
    public function showInvitation($token)
    {
        $invitation = Invitation::findByToken($token);

        if (!$invitation) {
            http_response_code(404);
            View::render('errors/404', ['message' => 'This invitation is invalid or does not exist.']);
            exit;
        }

        // The accept/decline forms must post the RAW token from the link.
        // ($invitation['token'] is the stored SHA-256 hash and would never match.)
        $invitation['token_raw'] = (string)$token;
        unset($invitation['token']);

        if (!empty($invitation['accepted_at']) || !empty($invitation['declined_at'])) {
            $message = !empty($invitation['accepted_at'])
                ? 'This invitation has already been accepted.'
                : 'This invitation was previously declined.';
            if (!Auth::check()) {
                http_response_code(410);
                View::render('errors/error', ['code' => 410, 'message' => $message]);
                return;
            }
            flash('info', $message);
            redirect(!empty($invitation['accepted_at']) ? '/projects/' . $invitation['project_id'] . '/files' : '/projects');
        }

        if (!empty($invitation['revoked_at'])) {
            http_response_code(410);
            View::render('errors/error', [
                'code'    => 410,
                'message' => 'This invitation has been revoked by the project owner.',
            ]);
            return;
        }

        if (Invitation::isExpired($invitation)) {
            http_response_code(410);
            View::render('errors/error', [
                'code'    => 410,
                'message' => 'This invitation has expired. Please request a new invitation.',
            ]);
            return;
        }

        // Not signed in: show the invitation and offer sign-in / sign-up.
        // The invitation page is remembered so the user returns here afterwards,
        // and the invited address is pre-filled on the registration form.
        // Accepting still requires a signed-in account with exactly this email.
        if (!Auth::check()) {
            Session::set('intended_url', '/invitations/' . rawurlencode($token));
            Session::set('invite_email', $invitation['email']);

            View::render('collaborators/invitation', [
                'invitation'    => $invitation,
                'guest'         => true,
                'hasAccount'    => User::emailExists($invitation['email']),
                'emailMismatch' => false,
                'pageTitle'     => 'Invitation: ' . $invitation['project_name'],
            ]);
            return;
        }

        // Email address mismatch check
        $currentUser = Auth::user();
        if (strtolower($currentUser['email']) !== strtolower($invitation['email'])) {
            View::render('collaborators/invitation', [
                'invitation'    => $invitation,
                'emailMismatch' => true,
                'currentEmail'  => $currentUser['email'],
                'pageTitle'     => 'Project Invitation',
            ]);
            return;
        }

        View::render('collaborators/invitation', [
            'invitation'    => $invitation,
            'emailMismatch' => false,
            'pageTitle'     => 'Invitation: ' . $invitation['project_name'],
        ]);
    }

    /**
     * Accept a project invitation.
     *
     * @param string $token
     * @return void
     */
    public function acceptInvitation($token)
    {
        Auth::requireLogin();
        CSRF::validateOrFail();

        $invitation = Invitation::findByToken($token);
        if (
            !$invitation
            || !empty($invitation['accepted_at'])
            || !empty($invitation['declined_at'])
            || !empty($invitation['revoked_at'])
            || Invitation::isExpired($invitation)
        ) {
            flash('error', 'Invitation is invalid, expired, or no longer active.');
            redirect('/projects');
        }

        $currentUser = Auth::user();
        if (strtolower($currentUser['email']) !== strtolower($invitation['email'])) {
            flash('error', 'This invitation was sent to a different email address.');
            redirect('/invitations/' . $token);
        }

        try {
            $accepted = Invitation::accept($token, Auth::id(), $currentUser['email']);
            Session::remove('invite_email');

            AuditEvent::log(
                Auth::id(),
                $invitation['project_id'],
                'collaborator.accept_invite',
                'project',
                $invitation['project_id'],
                ['role' => $invitation['role']]
            );

            if (!empty($accepted['already_member'])) {
                flash('info', 'You were already a member of ' . $invitation['project_name'] . '; your existing role was kept.');
            } else {
                flash('success', 'You have joined ' . $invitation['project_name'] . ' as ' . ($invitation['role'] === 'editor' ? 'an Editor' : 'a Viewer') . '.');
            }
            redirect('/projects/' . $invitation['project_id'] . '/files');
        } catch (\Exception $e) {
            Logger::exception($e, 'invitation.accept_failed', ['invitation_id' => (int)$invitation['id']], 'warning');
            flash('error', 'Failed to accept invitation. It may have expired or already been used.');
            redirect('/projects');
        }
    }

    /**
     * Decline a project invitation.
     *
     * @param string $token
     * @return void
     */
    public function declineInvitation($token)
    {
        Auth::requireLogin();
        CSRF::validateOrFail();

        $invitation = Invitation::findByToken($token);
        if (
            !$invitation
            || !empty($invitation['accepted_at'])
            || !empty($invitation['declined_at'])
            || !empty($invitation['revoked_at'])
            || Invitation::isExpired($invitation)
        ) {
            flash('error', 'Invitation is invalid, expired, or no longer active.');
            redirect('/projects');
        }

        $currentUser = Auth::user();
        if (strtolower($currentUser['email']) !== strtolower($invitation['email'])) {
            flash('error', 'This invitation was sent to a different email address.');
            redirect('/invitations/' . $token);
        }

        if (Invitation::decline($token, $currentUser['email'])) {
            AuditEvent::log(
                Auth::id(),
                $invitation['project_id'],
                'collaborator.decline_invite',
                'project',
                $invitation['project_id']
            );
            flash('info', 'Invitation declined.');
        } else {
            flash('error', 'Invitation could not be declined.');
        }

        redirect('/projects');
    }
}
