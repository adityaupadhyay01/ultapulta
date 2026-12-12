<?php

namespace App\Models;

use App\Core\Database;
use PDO;

/**
 * Invitation model.
 *
 * Handles team invitations, hashed verification tokens, expiration,
 * revocation, and single-use acceptance workflows.
 */
class Invitation
{
    /**
     * Hash a raw invitation token using SHA-256 for safe database storage/lookup.
     *
     * @param string $rawToken
     * @return string 64-character hex digest
     */
    public static function hashToken($rawToken)
    {
        return hash('sha256', (string)$rawToken);
    }

    /**
     * Find invitation by ID scoped to a project.
     *
     * @param int $id
     * @param int $projectId
     * @return array|null
     */
    public static function findForProject($id, $projectId)
    {
        $db = Database::connection();
        $stmt = $db->prepare('SELECT * FROM invitations WHERE id = :id AND project_id = :project_id');
        $stmt->execute([
            ':id'         => (int)$id,
            ':project_id' => (int)$projectId,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    /**
     * Find invitation by raw token (compares SHA-256 hash), including active project and inviter details.
     *
     * @param string $rawToken
     * @return array|null
     */
    public static function findByToken($rawToken)
    {
        $db = Database::connection();
        $stmt = $db->prepare('
            SELECT i.*, p.name AS project_name, p.description AS project_description,
                   u.name AS inviter_name, u.email AS inviter_email
            FROM invitations i
            INNER JOIN projects p ON p.id = i.project_id AND p.deleted_at IS NULL
            INNER JOIN users u ON u.id = i.invited_by
            WHERE i.token = :token
        ');
        $stmt->execute([':token' => self::hashToken($rawToken)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    /**
     * Check whether an invitation record has expired.
     *
     * @param array $invitation
     * @return bool
     */
    public static function isExpired(array $invitation)
    {
        if (empty($invitation['expires_at'])) {
            return false;
        }
        return strtotime($invitation['expires_at']) <= time();
    }

    /**
     * Get all active pending (non-accepted, non-declined, non-revoked, non-expired) invitations for a project.
     *
     * @param int $projectId
     * @return array
     */
    public static function findByProject($projectId)
    {
        $db = Database::connection();
        // Pending invitations, plus ones that expired in the last 30 days (so the
        // owner can issue a fresh link). is_expired tells them apart.
        $stmt = $db->prepare('
            SELECT i.id, i.project_id, i.email, i.role, i.invited_by, i.expires_at, i.created_at,
                   u.name AS inviter_name,
                   CASE WHEN i.expires_at <= :now THEN 1 ELSE 0 END AS is_expired,
                   (SELECT COUNT(*) FROM users ru WHERE ru.email = i.email) AS has_account
            FROM invitations i
            INNER JOIN users u ON u.id = i.invited_by
            WHERE i.project_id = :project_id
              AND i.accepted_at IS NULL
              AND i.declined_at IS NULL
              AND i.revoked_at IS NULL
              AND i.expires_at > :since
            ORDER BY i.created_at DESC
        ');
        $stmt->execute([
            ':project_id' => (int)$projectId,
            ':now'        => date('Y-m-d H:i:s'),
            ':since'      => date('Y-m-d H:i:s', time() - 30 * 86400),
        ]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Issue a new link for a pending (or recently expired) invitation.
     *
     * The stored hash is replaced, so the previous link stops working immediately.
     * The expiry restarts from now.
     *
     * @param int $id
     * @param int $projectId
     * @return string|null New raw token, or null if the invitation is no longer pending
     */
    public static function regenerate($id, $projectId)
    {
        $rawToken = bin2hex(random_bytes(32));
        $hours = max(1, (int)config('invitations.expiry_hours', 168));

        $db = Database::connection();
        $stmt = $db->prepare('
            UPDATE invitations
            SET token = :token, expires_at = :expires_at
            WHERE id = :id
              AND project_id = :project_id
              AND accepted_at IS NULL
              AND declined_at IS NULL
              AND revoked_at IS NULL
        ');
        $stmt->execute([
            ':token'      => self::hashToken($rawToken),
            ':expires_at' => date('Y-m-d H:i:s', time() + $hours * 3600),
            ':id'         => (int)$id,
            ':project_id' => (int)$projectId,
        ]);

        return $stmt->rowCount() > 0 ? $rawToken : null;
    }

    /**
     * Check if an active pending invitation already exists for this email in this project.
     *
     * @param int    $projectId
     * @param string $email
     * @return bool
     */
    public static function isPending($projectId, $email)
    {
        $db = Database::connection();
        $stmt = $db->prepare('
            SELECT COUNT(*) FROM invitations
            WHERE project_id = :project_id
              AND email = :email
              AND accepted_at IS NULL
              AND declined_at IS NULL
              AND revoked_at IS NULL
              AND expires_at > :now
        ');
        $stmt->execute([
            ':project_id' => (int)$projectId,
            ':email'      => strtolower(trim($email)),
            ':now'        => date('Y-m-d H:i:s'),
        ]);

        return (int)$stmt->fetchColumn() > 0;
    }

    /**
     * Create a new project invitation with a cryptographically secure token.
     * Stores only the SHA-256 hash of the token in the database.
     *
     * @param int      $projectId
     * @param string   $email
     * @param string   $role        'editor' or 'viewer'
     * @param int      $invitedBy   User ID of the inviter
     * @param int|null $expiryHours Optional custom expiry in hours
     * @return string The raw unhashed token to share with the invitee
     */
    public static function create($projectId, $email, $role, $invitedBy, $expiryHours = null)
    {
        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = self::hashToken($rawToken);
        $normalizedEmail = strtolower(trim($email));
        $hours = $expiryHours !== null ? (int)$expiryHours : (int)config('invitations.expiry_hours', 168);
        $hours = max(1, $hours);

        $now = date('Y-m-d H:i:s');
        $expiresAt = date('Y-m-d H:i:s', time() + ($hours * 3600));

        $db = Database::connection();
        $stmt = $db->prepare('
            INSERT INTO invitations (project_id, email, role, token, invited_by, expires_at, created_at)
            VALUES (:project_id, :email, :role, :token, :invited_by, :expires_at, :created_at)
        ');
        $stmt->execute([
            ':project_id' => (int)$projectId,
            ':email'      => $normalizedEmail,
            ':role'       => $role,
            ':token'      => $tokenHash,
            ':invited_by' => (int)$invitedBy,
            ':expires_at' => $expiresAt,
            ':created_at' => $now,
        ]);

        return $rawToken;
    }

    /**
     * Revoke an active pending invitation.
     *
     * @param int $id
     * @param int $projectId
     * @return bool True if an active invitation was revoked
     */
    public static function revoke($id, $projectId)
    {
        $db = Database::connection();
        $stmt = $db->prepare('
            UPDATE invitations
            SET revoked_at = :revoked_at
            WHERE id = :id
              AND project_id = :project_id
              AND accepted_at IS NULL
              AND declined_at IS NULL
              AND revoked_at IS NULL
        ');
        $stmt->execute([
            ':revoked_at' => date('Y-m-d H:i:s'),
            ':id'         => (int)$id,
            ':project_id' => (int)$projectId,
        ]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Accept an invitation atomically: single-use, non-expired, non-revoked, and email-bound.
     *
     * @param string $rawToken
     * @param int    $userId
     * @param string $userEmail
     * @return array The invitation details
     * @throws \RuntimeException
     */
    public static function accept($rawToken, $userId, $userEmail)
    {
        $db = Database::connection();
        $tokenHash = self::hashToken($rawToken);
        $now = date('Y-m-d H:i:s');
        $forUpdate = Database::forUpdateClause();

        Database::beginTransaction();

        try {
            $stmt = $db->prepare('
                SELECT i.*
                FROM invitations i
                INNER JOIN projects p ON p.id = i.project_id AND p.deleted_at IS NULL
                WHERE i.token = :token
                  AND i.accepted_at IS NULL
                  AND i.declined_at IS NULL
                  AND i.revoked_at IS NULL
                  AND i.expires_at > :now
            ' . $forUpdate);
            $stmt->execute([
                ':token' => $tokenHash,
                ':now'   => $now,
            ]);
            $invitation = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$invitation) {
                throw new \RuntimeException('Invitation is invalid, expired, revoked, or already used.');
            }

            if (strtolower($invitation['email']) !== strtolower(trim($userEmail))) {
                throw new \RuntimeException('This invitation is bound to a different email address.');
            }

            // Mark invitation accepted first (single-use enforcement)
            $updateStmt = $db->prepare('
                UPDATE invitations
                SET accepted_at = :accepted_at
                WHERE id = :id AND accepted_at IS NULL
            ');
            $updateStmt->execute([
                ':accepted_at' => $now,
                ':id'          => $invitation['id'],
            ]);

            if ($updateStmt->rowCount() !== 1) {
                throw new \RuntimeException('Invitation has already been accepted.');
            }

            // Check if already a member (e.g. added through another invitation meanwhile)
            $existing = ProjectMember::findByProjectAndUser($invitation['project_id'], $userId);
            if (!$existing) {
                ProjectMember::add($invitation['project_id'], $userId, $invitation['role']);
            }

            Database::commit();

            $invitation['already_member'] = (bool)$existing;
            return $invitation;
        } catch (\Exception $e) {
            Database::rollBack();
            throw $e;
        }
    }

    /**
     * Decline an invitation if still pending and bound to the acting user's email.
     *
     * @param string $rawToken
     * @param string $userEmail
     * @return bool
     */
    public static function decline($rawToken, $userEmail)
    {
        $db = Database::connection();
        $stmt = $db->prepare('
            UPDATE invitations
            SET declined_at = :declined_at
            WHERE token = :token
              AND email = :email
              AND accepted_at IS NULL
              AND declined_at IS NULL
              AND revoked_at IS NULL
              AND expires_at > :now
        ');
        $stmt->execute([
            ':declined_at' => date('Y-m-d H:i:s'),
            ':token'       => self::hashToken($rawToken),
            ':email'       => strtolower(trim($userEmail)),
            ':now'         => date('Y-m-d H:i:s'),
        ]);

        return $stmt->rowCount() > 0;
    }
}
