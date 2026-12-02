<?php

declare(strict_types=1);

function community_member(): array
{
    require_login();
    $user = current_user();
    if (!$user || !in_array($user['role'] ?? '', ['student', 'tf_student'], true)) {
        throw new RuntimeException('The student community is available to student accounts.');
    }
    if (($user['role'] ?? '') === 'tf_student' && ($user['approval_status'] ?? '') !== 'approved') {
        throw new RuntimeException('Your TF-student account must be approved before using the community.');
    }

    return $user;
}

function community_profile(int $userId): array
{
    $pdo = get_db();
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $insert = $pdo->prepare(
            "INSERT IGNORE INTO community_profiles (user_id, anonymous_name) VALUES (?, 'Anonymous Student')"
        );
    } else {
        $insert = $pdo->prepare(
            "INSERT OR IGNORE INTO community_profiles (user_id, anonymous_name) VALUES (?, 'Anonymous Student')"
        );
    }
    $insert->execute([$userId]);
    $query = $pdo->prepare(
        'SELECT anonymous_name, anonymous_enabled, anonymous_avatar_path, anonymous_avatar_mime
         FROM community_profiles WHERE user_id = ? LIMIT 1'
    );
    $query->execute([$userId]);
    $profile = $query->fetch();
    if (!$profile) {
        throw new RuntimeException('Unable to load your anonymous profile.');
    }

    return $profile;
}

function community_lower(string $value): string
{
    return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
}

function community_users_blocked(PDO $pdo, int $firstUserId, int $secondUserId): bool
{
    $blocked = $pdo->prepare(
        "SELECT 1 FROM community_user_relations
         WHERE relation_type = 'block'
           AND ((owner_user_id = ? AND target_user_id = ?)
             OR (owner_user_id = ? AND target_user_id = ?))
         LIMIT 1"
    );
    $blocked->execute([$firstUserId, $secondUserId, $secondUserId, $firstUserId]);

    return (bool) $blocked->fetchColumn();
}

function community_remove_private_media(?string $storedName): void
{
    if ($storedName === null || $storedName === '') {
        return;
    }
    if (!preg_match('/^[a-f0-9]{64}\.bin$/D', $storedName)) {
        error_log('Community media has an invalid stored filename and was not removed.');
        return;
    }

    $path = APP_PRIVATE_ROOT . DIRECTORY_SEPARATOR . 'community-attachments' . DIRECTORY_SEPARATOR . $storedName;
    if (is_file($path) && !unlink($path)) {
        error_log('Unable to remove a deleted community attachment.');
    }
}

function community_reaction_types(): array
{
    return [
        'like' => ['label' => 'Like', 'emoji' => '👍'],
        'love' => ['label' => 'Love', 'emoji' => '❤️'],
        'haha' => ['label' => 'Haha', 'emoji' => '😂'],
        'wow' => ['label' => 'Wow', 'emoji' => '😮'],
        'sad' => ['label' => 'Sad', 'emoji' => '😢'],
        'angry' => ['label' => 'Angry', 'emoji' => '😡'],
        'care' => ['label' => 'Care', 'emoji' => '🤗'],
    ];
}

function community_save_anonymous_name(
    string $name,
    bool $enabled,
    array $user,
    ?array $newAvatar = null,
    bool $resetAvatar = false
): void
{
    $length = preg_match_all('/./us', $name, $characters);
    if ($length === false || $length < 2 || $length > 40 || preg_match('/[\p{C}<>]/u', $name)) {
        throw new RuntimeException('Your anonymous name must be 2–40 characters and cannot contain markup.');
    }

    $normalized = community_lower($name);
    foreach (['admin', 'administrator', 'moderator', 'support staff', 'system'] as $reserved) {
        if (strpos($normalized, $reserved) !== false) {
            throw new RuntimeException('That anonymous name is reserved for staff or system accounts.');
        }
    }

    $emailName = strtolower((string) strstr((string) $user['email'], '@', true));
    $realName = community_lower(trim((string) $user['first_name'] . ' ' . (string) $user['last_name']));
    if ($normalized === $realName || ($emailName !== '' && $normalized === $emailName)) {
        throw new RuntimeException('Your anonymous name cannot identify or impersonate an account.');
    }

    $pdo = get_db();
    $existingUsers = $pdo->query("SELECT first_name, last_name, email FROM users WHERE role IN ('student', 'tf_student', 'admin')");
    foreach ($existingUsers->fetchAll() as $existingUser) {
        $fullName = community_lower(trim((string) $existingUser['first_name'] . ' ' . (string) $existingUser['last_name']));
        $otherEmailName = strtolower((string) strstr((string) $existingUser['email'], '@', true));
        if ($normalized === $fullName || ($otherEmailName !== '' && $normalized === $otherEmailName)) {
            throw new RuntimeException('That name matches an account and cannot be used as an anonymous identity.');
        }
    }

    $existingProfile = community_profile((int) $user['id']);
    $avatarPath = $resetAvatar ? null : ($existingProfile['anonymous_avatar_path'] ?? null);
    $avatarMime = $resetAvatar ? null : ($existingProfile['anonymous_avatar_mime'] ?? null);
    if ($newAvatar !== null) {
        $avatarPath = $newAvatar['path'];
        $avatarMime = $newAvatar['mime'];
    }

    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $save = $pdo->prepare(
            'INSERT INTO community_profiles
                (user_id, anonymous_name, anonymous_enabled, anonymous_avatar_path, anonymous_avatar_mime)
             VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE anonymous_name = VALUES(anonymous_name),
             anonymous_enabled = VALUES(anonymous_enabled),
             anonymous_avatar_path = VALUES(anonymous_avatar_path),
             anonymous_avatar_mime = VALUES(anonymous_avatar_mime), updated_at = CURRENT_TIMESTAMP'
        );
    } else {
        $save = $pdo->prepare(
            'INSERT INTO community_profiles
                (user_id, anonymous_name, anonymous_enabled, anonymous_avatar_path, anonymous_avatar_mime)
             VALUES (?, ?, ?, ?, ?)
             ON CONFLICT(user_id) DO UPDATE SET anonymous_name = excluded.anonymous_name,
             anonymous_enabled = excluded.anonymous_enabled,
             anonymous_avatar_path = excluded.anonymous_avatar_path,
             anonymous_avatar_mime = excluded.anonymous_avatar_mime, updated_at = CURRENT_TIMESTAMP'
        );
    }
    $save->execute([(int) $user['id'], $name, $enabled ? 1 : 0, $avatarPath, $avatarMime]);
    if (
        ($resetAvatar || $newAvatar !== null)
        && !empty($existingProfile['anonymous_avatar_path'])
        && $existingProfile['anonymous_avatar_path'] !== $avatarPath
    ) {
        $oldAvatarName = (string) $existingProfile['anonymous_avatar_path'];
        if (preg_match('/^[a-f0-9]{64}\.bin$/D', $oldAvatarName)) {
            $oldAvatarPath = APP_PRIVATE_ROOT . DIRECTORY_SEPARATOR . 'community-anonymous-avatars'
                . DIRECTORY_SEPARATOR . $oldAvatarName;
            if (is_file($oldAvatarPath) && !unlink($oldAvatarPath)) {
                error_log('Unable to remove a replaced anonymous community avatar.');
            }
        }
    }
}

function handle_community_action(string $action): void
{
    $user = current_user();
    $pdo = get_db();

    if ($action === 'community_save_settings') {
        $user = community_member();
        $name = trim((string) ($_POST['anonymous_name'] ?? ''));
        $enabled = ($_POST['anonymous_enabled'] ?? '') === '1';
        $newAvatar = null;
        if (
            isset($_FILES['anonymous_avatar'])
            && is_array($_FILES['anonymous_avatar'])
            && (int) ($_FILES['anonymous_avatar']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE
        ) {
            $newAvatar = store_private_image_upload('anonymous_avatar', 'community-anonymous-avatars');
        }
        try {
            community_save_anonymous_name(
                $name,
                $enabled,
                $user,
                $newAvatar,
                ($_POST['reset_anonymous_avatar'] ?? '') === '1'
            );
        } catch (Throwable $exception) {
            if ($newAvatar !== null) {
                $newAvatarPath = APP_PRIVATE_ROOT . DIRECTORY_SEPARATOR . 'community-anonymous-avatars'
                    . DIRECTORY_SEPARATOR . $newAvatar['path'];
                if (is_file($newAvatarPath) && !unlink($newAvatarPath)) {
                    error_log('Unable to remove an anonymous avatar after a failed settings update.');
                }
            }
            throw $exception;
        }
        log_audit((int) $user['id'], 'community_anonymous_name_updated', 'Updated anonymous display name');
        flash('success', 'Your anonymous display name was saved. Existing posts and comments keep their original names.');
        redirect('community-settings');
    }

    if ($action === 'community_set_relation') {
        $user = community_member();
        $targetId = (int) ($_POST['target_user_id'] ?? 0);
        $relationType = (string) ($_POST['relation_type'] ?? '');
        if ($targetId < 1 || $targetId === (int) $user['id'] || !in_array($relationType, ['mute', 'block'], true)) {
            throw new RuntimeException('Choose a valid user and mute or block action.');
        }
        $target = $pdo->prepare(
            "SELECT id FROM users
             WHERE id = ? AND (role = 'student' OR (role = 'tf_student' AND approval_status = 'approved'))
               AND approval_status <> 'suspended'
             LIMIT 1"
        );
        $target->execute([$targetId]);
        if (!$target->fetchColumn()) {
            throw new RuntimeException('That community account is unavailable.');
        }
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $save = $pdo->prepare(
                'INSERT INTO community_user_relations (owner_user_id, target_user_id, relation_type)
                 VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE relation_type = VALUES(relation_type), created_at = CURRENT_TIMESTAMP'
            );
        } else {
            $save = $pdo->prepare(
                'INSERT INTO community_user_relations (owner_user_id, target_user_id, relation_type)
                 VALUES (?, ?, ?)
                 ON CONFLICT(owner_user_id, target_user_id)
                 DO UPDATE SET relation_type = excluded.relation_type, created_at = CURRENT_TIMESTAMP'
            );
        }
        $save->execute([(int) $user['id'], $targetId, $relationType]);
        $relationLabel = $relationType === 'mute' ? 'muted' : 'blocked';
        log_audit((int) $user['id'], 'community_user_' . $relationType, $relationLabel . ' community account #' . $targetId);
        flash('success', $relationType === 'mute' ? 'That account’s posts are muted in your feed.' : 'That account is blocked.');
        redirect('community');
    }

    if ($action === 'community_remove_relation') {
        $user = community_member();
        $targetId = (int) ($_POST['target_user_id'] ?? 0);
        if ($targetId < 1 || $targetId === (int) $user['id']) {
            throw new RuntimeException('Choose a valid account to unblock or unmute.');
        }
        $remove = $pdo->prepare(
            'DELETE FROM community_user_relations WHERE owner_user_id = ? AND target_user_id = ?'
        );
        $remove->execute([(int) $user['id'], $targetId]);
        if ($remove->rowCount() !== 1) {
            throw new RuntimeException('That account is not currently muted or blocked.');
        }
        log_audit((int) $user['id'], 'community_user_relation_removed', 'Removed a mute/block for community account #' . $targetId);
        flash('success', 'The mute or block was removed.');
        redirect('community-settings');
    }

    if ($action === 'community_create_post') {
        $user = community_member();
        if (rate_limit_exceeded('community-post', 5, 300)) {
            throw new RuntimeException('You are posting too quickly. Please wait a few minutes.');
        }
        $content = trim((string) ($_POST['content'] ?? ''));
        $length = preg_match_all('/./us', $content, $characters);
        if ($content === '' || $length === false || $length > 5000) {
            throw new RuntimeException('Posts must contain 1 to 5,000 characters.');
        }
        $visibility = (string) ($_POST['visibility'] ?? 'public');
        if (!in_array($visibility, ['public', 'private'], true)) {
            throw new RuntimeException('Choose a valid post visibility.');
        }
        $anonymous = ($_POST['is_anonymous'] ?? '') === '1';
        $profile = community_profile((int) $user['id']);
        if ($anonymous && (int) $profile['anonymous_enabled'] !== 1) {
            throw new RuntimeException('Enable Anonymous Mode in your community settings before posting anonymously.');
        }
        $displayName = $anonymous
            ? (string) $profile['anonymous_name']
            : trim((string) $user['first_name'] . ' ' . (string) $user['last_name']);
        $image = null;
        $video = null;
        if (
            isset($_FILES['image'])
            && is_array($_FILES['image'])
            && (int) ($_FILES['image']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE
        ) {
            $image = store_private_image_upload('image', 'community-attachments');
        }
        if (
            isset($_FILES['video'])
            && is_array($_FILES['video'])
            && (int) ($_FILES['video']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE
        ) {
            if ($image !== null) {
                $imagePath = APP_PRIVATE_ROOT . DIRECTORY_SEPARATOR . 'community-attachments' . DIRECTORY_SEPARATOR . $image['path'];
                if (is_file($imagePath) && !unlink($imagePath)) {
                    error_log('Unable to remove a community image after selecting both media types.');
                }
                throw new RuntimeException('Attach either one image or one video, not both.');
            }
            $video = store_private_video_upload('video', 'community-attachments');
        }
        try {
            $insert = $pdo->prepare(
                'INSERT INTO community_posts
                    (user_id, content, is_anonymous, display_name_snapshot, image_path, image_mime,
                     video_path, video_mime, visibility)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $insert->execute([
                (int) $user['id'],
                $content,
                $anonymous ? 1 : 0,
                $displayName,
                $image['path'] ?? null,
                $image['mime'] ?? null,
                $video['path'] ?? null,
                $video['mime'] ?? null,
                $visibility,
            ]);
            $postId = (int) $pdo->lastInsertId();
        } catch (Throwable $exception) {
            if ($image !== null) {
                $imagePath = APP_PRIVATE_ROOT . DIRECTORY_SEPARATOR . 'community-attachments' . DIRECTORY_SEPARATOR . $image['path'];
                if (is_file($imagePath) && !unlink($imagePath)) {
                    error_log('Unable to remove a community image after a failed post.');
                }
            }
            if ($video !== null) {
                $videoPath = APP_PRIVATE_ROOT . DIRECTORY_SEPARATOR . 'community-attachments' . DIRECTORY_SEPARATOR . $video['path'];
                if (is_file($videoPath) && !unlink($videoPath)) {
                    error_log('Unable to remove a community video after a failed post.');
                }
            }
            throw $exception;
        }
        log_audit((int) $user['id'], 'community_post_created', 'Created community post #' . $postId);
        flash('success', 'Your post was published.');
        redirect('community');
    }

    if ($action === 'community_edit_post') {
        $user = community_member();
        $postId = (int) ($_POST['post_id'] ?? 0);
        $content = trim((string) ($_POST['content'] ?? ''));
        $length = preg_match_all('/./us', $content, $characters);
        if ($postId < 1 || $content === '' || $length === false || $length > 5000) {
            throw new RuntimeException('Enter a valid post with up to 5,000 characters.');
        }
        $update = $pdo->prepare(
            'UPDATE community_posts SET content = ?, updated_at = CURRENT_TIMESTAMP
             WHERE id = ? AND user_id = ? AND is_removed = 0'
        );
        $update->execute([$content, $postId, (int) $user['id']]);
        if ($update->rowCount() !== 1) {
            throw new RuntimeException('That post is unavailable or you do not have permission to edit it.');
        }
        log_audit((int) $user['id'], 'community_post_edited', 'Edited community post #' . $postId);
        flash('success', 'Your post was updated.');
        redirect('community');
    }

    if ($action === 'community_delete_post') {
        $user = community_member();
        $postId = (int) ($_POST['post_id'] ?? 0);
        $mediaQuery = $pdo->prepare(
            'SELECT image_path, video_path FROM community_posts WHERE id = ? AND user_id = ? LIMIT 1'
        );
        $mediaQuery->execute([$postId, (int) $user['id']]);
        $media = $mediaQuery->fetch();
        if ($postId < 1 || !$media) {
            throw new RuntimeException('That post is unavailable or you do not have permission to delete it.');
        }
        $delete = $pdo->prepare('DELETE FROM community_posts WHERE id = ? AND user_id = ?');
        $delete->execute([$postId, (int) $user['id']]);
        if ($postId < 1 || $delete->rowCount() !== 1) {
            throw new RuntimeException('That post is unavailable or you do not have permission to delete it.');
        }
        community_remove_private_media($media['image_path'] ?? null);
        community_remove_private_media($media['video_path'] ?? null);
        log_audit((int) $user['id'], 'community_post_deleted', 'Deleted community post #' . $postId);
        flash('success', 'Your post was deleted.');
        redirect('community');
    }

    if ($action === 'community_add_comment') {
        $user = community_member();
        if (rate_limit_exceeded('community-comment', 15, 60)) {
            throw new RuntimeException('You are commenting too quickly. Please wait a moment.');
        }
        $postId = (int) ($_POST['post_id'] ?? 0);
        $parentId = (int) ($_POST['parent_comment_id'] ?? 0);
        $content = trim((string) ($_POST['content'] ?? ''));
        $length = preg_match_all('/./us', $content, $characters);
        if ($postId < 1 || $parentId < 0 || $content === '' || $length === false || $length > 2000) {
            throw new RuntimeException('Comments must contain 1 to 2,000 characters.');
        }
        $postQuery = $pdo->prepare('SELECT user_id, visibility FROM community_posts WHERE id = ? AND is_removed = 0 LIMIT 1');
        $postQuery->execute([$postId]);
        $post = $postQuery->fetch();
        if (!$post) {
            throw new RuntimeException('That post is no longer available.');
        }
        if (community_users_blocked($pdo, (int) $user['id'], (int) $post['user_id'])) {
            throw new RuntimeException('You cannot interact with a user you have blocked or who has blocked you.');
        }
        if ($post['visibility'] === 'private' && (int) $post['user_id'] !== (int) $user['id']) {
            throw new RuntimeException('That post is private.');
        }
        if ($parentId > 0) {
            $parentQuery = $pdo->prepare(
                'SELECT id, user_id, parent_comment_id FROM community_comments
                 WHERE id = ? AND post_id = ? AND is_removed = 0 LIMIT 1'
            );
            $parentQuery->execute([$parentId, $postId]);
            $parent = $parentQuery->fetch();
            if (!$parent || !empty($parent['parent_comment_id'])) {
                throw new RuntimeException('Replies can be added to an available top-level comment only.');
            }
            if (community_users_blocked($pdo, (int) $user['id'], (int) $parent['user_id'])) {
                throw new RuntimeException('You cannot reply to a user you have blocked or who has blocked you.');
            }
        }
        $anonymous = ($_POST['is_anonymous'] ?? '') === '1';
        $profile = community_profile((int) $user['id']);
        if ($anonymous && (int) $profile['anonymous_enabled'] !== 1) {
            throw new RuntimeException('Enable Anonymous Mode in your community settings before commenting anonymously.');
        }
        $displayName = $anonymous
            ? (string) $profile['anonymous_name']
            : trim((string) $user['first_name'] . ' ' . (string) $user['last_name']);
        $insert = $pdo->prepare(
            'INSERT INTO community_comments (post_id, user_id, parent_comment_id, content, is_anonymous, display_name_snapshot)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $insert->execute([$postId, (int) $user['id'], $parentId > 0 ? $parentId : null, $content, $anonymous ? 1 : 0, $displayName]);
        $recipientId = $parentId > 0 ? (int) ($parent['user_id'] ?? 0) : (int) $post['user_id'];
        if ($parentId > 0) {
            $parentOwner = $pdo->prepare('SELECT user_id FROM community_comments WHERE id = ? LIMIT 1');
            $parentOwner->execute([$parentId]);
            $recipientId = (int) $parentOwner->fetchColumn();
        }
        if ($recipientId > 0 && $recipientId !== (int) $user['id']) {
            create_notification($recipientId, $displayName . ' commented on a community post.');
        }
        flash('success', $parentId > 0 ? 'Your reply was added.' : 'Your comment was added.');
        redirect('community');
    }

    if ($action === 'community_edit_comment') {
        $user = community_member();
        $commentId = (int) ($_POST['comment_id'] ?? 0);
        $content = trim((string) ($_POST['content'] ?? ''));
        $length = preg_match_all('/./us', $content, $characters);
        if ($commentId < 1 || $content === '' || $length === false || $length > 2000) {
            throw new RuntimeException('Enter a valid comment with up to 2,000 characters.');
        }
        $update = $pdo->prepare(
            'UPDATE community_comments SET content = ?, updated_at = CURRENT_TIMESTAMP
             WHERE id = ? AND user_id = ? AND is_removed = 0'
        );
        $update->execute([$content, $commentId, (int) $user['id']]);
        if ($update->rowCount() !== 1) {
            throw new RuntimeException('That comment is unavailable or you do not have permission to edit it.');
        }
        flash('success', 'Your comment was updated.');
        redirect('community');
    }

    if ($action === 'community_delete_comment') {
        $user = community_member();
        $commentId = (int) ($_POST['comment_id'] ?? 0);
        $delete = $pdo->prepare('DELETE FROM community_comments WHERE id = ? AND user_id = ?');
        $delete->execute([$commentId, (int) $user['id']]);
        if ($commentId < 1 || $delete->rowCount() !== 1) {
            throw new RuntimeException('That comment is unavailable or you do not have permission to delete it.');
        }
        flash('success', 'Your comment was deleted.');
        redirect('community');
    }

    if ($action === 'community_toggle_reaction') {
        $user = community_member();
        $postId = (int) ($_POST['post_id'] ?? 0);
        if ($postId < 1) {
            throw new RuntimeException('Choose a valid post to react to.');
        }
        $available = $pdo->prepare(
            'SELECT user_id FROM community_posts
             WHERE id = ? AND is_removed = 0 AND (visibility = ? OR user_id = ?) LIMIT 1'
        );
        $available->execute([$postId, 'public', (int) $user['id']]);
        $postOwnerId = $available->fetchColumn();
        if ($postOwnerId === false) {
            throw new RuntimeException('That post is no longer available.');
        }
        if (community_users_blocked($pdo, (int) $user['id'], (int) $postOwnerId)) {
            throw new RuntimeException('You cannot react to a user you have blocked or who has blocked you.');
        }
        $reactionType = (string) ($_POST['reaction_type'] ?? 'like');
        $reactionTypes = community_reaction_types();
        if (!isset($reactionTypes[$reactionType])) {
            throw new RuntimeException('Choose a valid reaction.');
        }
        $existing = $pdo->prepare('SELECT reaction_type FROM community_post_reactions WHERE post_id = ? AND user_id = ?');
        $existing->execute([$postId, (int) $user['id']]);
        $currentReaction = $existing->fetchColumn();
        $wasReacted = $currentReaction !== false;
        if ($currentReaction === $reactionType) {
            $save = $pdo->prepare('DELETE FROM community_post_reactions WHERE post_id = ? AND user_id = ?');
            $save->execute([$postId, (int) $user['id']]);
        } elseif ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $save = $pdo->prepare(
                'INSERT INTO community_post_reactions (post_id, user_id, reaction_type) VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE reaction_type = VALUES(reaction_type), created_at = CURRENT_TIMESTAMP'
            );
            $save->execute([$postId, (int) $user['id'], $reactionType]);
        } else {
            $save = $pdo->prepare(
                'INSERT INTO community_post_reactions (post_id, user_id, reaction_type) VALUES (?, ?, ?)
                 ON CONFLICT(post_id, user_id) DO UPDATE SET reaction_type = excluded.reaction_type, created_at = CURRENT_TIMESTAMP'
            );
            $save->execute([$postId, (int) $user['id'], $reactionType]);
        }
        $postOwner = $pdo->prepare('SELECT user_id FROM community_posts WHERE id = ?');
        $postOwner->execute([$postId]);
        $ownerId = (int) $postOwner->fetchColumn();
        if (!$wasReacted && $ownerId > 0 && $ownerId !== (int) $user['id']) {
            create_notification($ownerId, 'Someone reacted to your community post.');
        }
        redirect('community');
    }

    if ($action === 'community_toggle_comment_reaction') {
        $user = community_member();
        $commentId = (int) ($_POST['comment_id'] ?? 0);
        $comment = $pdo->prepare(
            'SELECT c.user_id, p.user_id AS post_owner_id, p.visibility FROM community_comments c
             JOIN community_posts p ON p.id = c.post_id
             WHERE c.id = ? AND c.is_removed = 0 AND p.is_removed = 0 LIMIT 1'
        );
        $comment->execute([$commentId]);
        $commentInfo = $comment->fetch();
        if ($commentId < 1 || !$commentInfo) {
            throw new RuntimeException('That comment is no longer available.');
        }
        if ($commentInfo['visibility'] === 'private' && (int) $commentInfo['post_owner_id'] !== (int) $user['id']) {
            throw new RuntimeException('That post is private.');
        }
        if (community_users_blocked($pdo, (int) $user['id'], (int) $commentInfo['post_owner_id'])) {
            throw new RuntimeException('You cannot interact with a user you have blocked or who has blocked you.');
        }
        $commentOwner = (int) $commentInfo['user_id'];
        if (community_users_blocked($pdo, (int) $user['id'], $commentOwner)) {
            throw new RuntimeException('You cannot interact with a user you have blocked or who has blocked you.');
        }
        $reactionType = (string) ($_POST['reaction_type'] ?? 'like');
        $reactionTypes = community_reaction_types();
        if (!isset($reactionTypes[$reactionType])) {
            throw new RuntimeException('Choose a valid reaction.');
        }
        $existing = $pdo->prepare('SELECT reaction_type FROM community_comment_reactions WHERE comment_id = ? AND user_id = ?');
        $existing->execute([$commentId, (int) $user['id']]);
        $currentReaction = $existing->fetchColumn();
        $wasReacted = $currentReaction !== false;
        if ($currentReaction === $reactionType) {
            $save = $pdo->prepare('DELETE FROM community_comment_reactions WHERE comment_id = ? AND user_id = ?');
            $save->execute([$commentId, (int) $user['id']]);
        } elseif ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $save = $pdo->prepare(
                'INSERT INTO community_comment_reactions (comment_id, user_id, reaction_type) VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE reaction_type = VALUES(reaction_type), created_at = CURRENT_TIMESTAMP'
            );
            $save->execute([$commentId, (int) $user['id'], $reactionType]);
        } else {
            $save = $pdo->prepare(
                'INSERT INTO community_comment_reactions (comment_id, user_id, reaction_type) VALUES (?, ?, ?)
                 ON CONFLICT(comment_id, user_id) DO UPDATE SET reaction_type = excluded.reaction_type, created_at = CURRENT_TIMESTAMP'
            );
            $save->execute([$commentId, (int) $user['id'], $reactionType]);
        }
        if (!$wasReacted && $commentOwner !== (int) $user['id']) {
            create_notification($commentOwner, 'Someone liked your community comment.');
        }
        redirect('community');
    }

    if ($action === 'community_report') {
        $user = community_member();
        $kind = (string) ($_POST['target_kind'] ?? '');
        $targetId = (int) ($_POST['target_id'] ?? 0);
        $reason = trim((string) ($_POST['reason'] ?? ''));
        if (!in_array($kind, ['post', 'comment'], true) || $targetId < 1 || $reason === '' || strlen($reason) > 500) {
            throw new RuntimeException('Select content and provide a report reason of up to 500 characters.');
        }
        $column = $kind === 'post' ? 'post_id' : 'comment_id';
        if ($kind === 'post') {
            $available = $pdo->prepare('SELECT user_id, visibility FROM community_posts WHERE id = ? AND is_removed = 0 LIMIT 1');
        } else {
            $available = $pdo->prepare(
                'SELECT p.user_id, p.visibility FROM community_comments c
                 JOIN community_posts p ON p.id = c.post_id
                 WHERE c.id = ? AND c.is_removed = 0 AND p.is_removed = 0 LIMIT 1'
            );
        }
        $available->execute([$targetId]);
        $target = $available->fetch();
        if (!$target || ($target['visibility'] === 'private' && (int) $target['user_id'] !== (int) $user['id'])) {
            throw new RuntimeException('That content is no longer available.');
        }
        if (community_users_blocked($pdo, (int) $user['id'], (int) $target['user_id'])) {
            throw new RuntimeException('You cannot report content from a blocked account.');
        }
        $existing = $pdo->prepare(
            "SELECT id FROM community_reports WHERE {$column} = ? AND reporter_id = ? AND status = 'open' LIMIT 1"
        );
        $existing->execute([$targetId, (int) $user['id']]);
        if (!$existing->fetchColumn()) {
            $insert = $pdo->prepare(
                "INSERT INTO community_reports ({$column}, reporter_id, reason) VALUES (?, ?, ?)"
            );
            $insert->execute([$targetId, (int) $user['id'], $reason]);
            $adminId = admin_user_id();
            if ($adminId !== null) {
                create_notification($adminId, 'A student community item was reported for moderator review.');
            }
        }
        flash('success', 'Thank you. Your report was sent to the moderators.');
        redirect('community');
    }

    if ($action === 'community_authorize_identity') {
        require_admin();
        $reportId = (int) ($_POST['report_id'] ?? 0);
        $reason = trim((string) ($_POST['authorization_reason'] ?? ''));
        if ($reportId < 1 || strlen($reason) < 15 || strlen($reason) > 500) {
            throw new RuntimeException('Provide a legitimate moderation purpose (15–500 characters) to authorize identity access.');
        }
        $authorize = $pdo->prepare(
            "UPDATE community_reports
             SET identity_authorized_by = ?, identity_authorized_at = CURRENT_TIMESTAMP
             WHERE id = ? AND status = 'open' AND identity_authorized_at IS NULL"
        );
        $authorize->execute([(int) current_user()['id'], $reportId]);
        if ($authorize->rowCount() !== 1) {
            throw new RuntimeException('That report is unavailable or identity access was already authorized.');
        }
        log_audit((int) current_user()['id'], 'community_identity_access_authorized', 'Authorized identity access for community report #' . $reportId . ': ' . $reason);
        flash('success', 'Identity access was authorized and recorded in the moderation log.');
        redirect('community-moderation');
    }

    if ($action === 'community_moderate_remove') {
        require_admin();
        $reportId = (int) ($_POST['report_id'] ?? 0);
        $reportQuery = $pdo->prepare("SELECT post_id, comment_id FROM community_reports WHERE id = ? AND status = 'open' LIMIT 1");
        $reportQuery->execute([$reportId]);
        $report = $reportQuery->fetch();
        if (!$report) {
            throw new RuntimeException('That report is no longer open.');
        }
        if ($report['post_id'] !== null) {
            $remove = $pdo->prepare('UPDATE community_posts SET is_removed = 1 WHERE id = ?');
            $remove->execute([(int) $report['post_id']]);
        } else {
            $commentId = (int) $report['comment_id'];
            $remove = $pdo->prepare('UPDATE community_comments SET is_removed = 1 WHERE id = ?');
            $remove->execute([$commentId]);
            $removeReplies = $pdo->prepare(
                'UPDATE community_comments SET is_removed = 1 WHERE parent_comment_id = ?'
            );
            $removeReplies->execute([$commentId]);
        }
        $resolve = $pdo->prepare("UPDATE community_reports SET status = 'resolved' WHERE id = ?");
        $resolve->execute([$reportId]);
        log_audit((int) current_user()['id'], 'community_content_removed', 'Removed reported community content for report #' . $reportId);
        flash('success', 'The reported content was removed and the report resolved.');
        redirect('community-moderation');
    }

    if ($action === 'community_suspend_user') {
        require_admin();
        $reportId = (int) ($_POST['report_id'] ?? 0);
        $reason = trim((string) ($_POST['suspension_reason'] ?? ''));
        if (strlen($reason) < 10 || strlen($reason) > 500) {
            throw new RuntimeException('Provide a suspension reason of 10–500 characters.');
        }
        $reportQuery = $pdo->prepare(
            "SELECT r.post_id, r.comment_id, r.identity_authorized_at,
                    COALESCE(p.user_id, c.user_id) AS target_user_id
             FROM community_reports r
             LEFT JOIN community_posts p ON p.id = r.post_id
             LEFT JOIN community_comments c ON c.id = r.comment_id
             WHERE r.id = ? AND r.status = 'open' LIMIT 1"
        );
        $reportQuery->execute([$reportId]);
        $report = $reportQuery->fetch();
        if (!$report || empty($report['identity_authorized_at']) || empty($report['target_user_id'])) {
            throw new RuntimeException('Authorize identity access for an open report before suspending an account.');
        }
        $targetId = (int) $report['target_user_id'];
        $target = $pdo->prepare("SELECT role, approval_status FROM users WHERE id = ? AND role IN ('student', 'tf_student') LIMIT 1");
        $target->execute([$targetId]);
        $targetUser = $target->fetch();
        if (!$targetUser || $targetUser['approval_status'] === 'suspended') {
            throw new RuntimeException('That account cannot be suspended.');
        }
        $pdo->beginTransaction();
        try {
            $suspend = $pdo->prepare(
                'INSERT INTO community_suspensions (user_id, previous_approval_status, reason, suspended_by)
                 VALUES (?, ?, ?, ?)'
            );
            $suspend->execute([$targetId, (string) $targetUser['approval_status'], $reason, (int) current_user()['id']]);
            $pdo->prepare("UPDATE users SET approval_status = 'suspended' WHERE id = ?")->execute([$targetId]);
            log_audit((int) current_user()['id'], 'community_user_suspended', 'Suspended account #' . $targetId . ' via report #' . $reportId . ': ' . $reason);
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
        flash('success', 'The account was suspended and the action was recorded.');
        redirect('community-moderation');
    }

    if ($action === 'community_restore_user') {
        require_admin();
        $targetId = (int) ($_POST['user_id'] ?? 0);
        $pdo->beginTransaction();
        try {
            $suspension = $pdo->prepare('SELECT previous_approval_status FROM community_suspensions WHERE user_id = ?');
            $suspension->execute([$targetId]);
            $previousStatus = $suspension->fetchColumn();
            if ($targetId < 1 || $previousStatus === false) {
                throw new RuntimeException('That suspended account could not be found.');
            }
            $pdo->prepare('UPDATE users SET approval_status = ? WHERE id = ?')->execute([$previousStatus, $targetId]);
            $pdo->prepare('DELETE FROM community_suspensions WHERE user_id = ?')->execute([$targetId]);
            log_audit((int) current_user()['id'], 'community_user_restored', 'Restored suspended account #' . $targetId);
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
        flash('success', 'The account was restored.');
        redirect('community-moderation');
    }

    throw new RuntimeException('Unsupported community action.');
}

function community_form(string $action, array $fields, string $button, string $class = ''): string
{
    $markup = '<form method="post" class="community-inline-form ' . htmlspecialchars($class, ENT_QUOTES, 'UTF-8') . '">'
        . '<input type="hidden" name="action" value="' . htmlspecialchars($action, ENT_QUOTES, 'UTF-8') . '">'
        . '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '">';
    foreach ($fields as $name => $value) {
        $markup .= '<input type="hidden" name="' . htmlspecialchars((string) $name, ENT_QUOTES, 'UTF-8')
            . '" value="' . htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8') . '">';
    }
    $markup .= '<button class="btn btn-sm btn-outline-secondary" type="submit">' . htmlspecialchars($button, ENT_QUOTES, 'UTF-8') . '</button></form>';

    return $markup;
}

function community_render_reaction_picker(
    string $action,
    string $targetField,
    int $targetId,
    array $counts,
    ?string $currentReaction
): string {
    $reactionTypes = community_reaction_types();
    $total = array_sum($counts);
    $selectedEmoji = isset($reactionTypes[$currentReaction ?? ''])
        ? $reactionTypes[$currentReaction]['emoji']
        : '👍';
    $markup = '<details class="community-reaction-picker"><summary aria-label="Hold or tap to choose a reaction">'
        . $selectedEmoji . ' <span>React' . ($total > 0 ? ' · ' . $total : '') . '</span></summary><div class="community-reaction-menu">';
    foreach ($reactionTypes as $type => $reaction) {
        $count = (int) ($counts[$type] ?? 0);
        $markup .= '<form method="post"><input type="hidden" name="action" value="' . htmlspecialchars($action, ENT_QUOTES, 'UTF-8') . '">'
            . '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '">'
            . '<input type="hidden" name="' . htmlspecialchars($targetField, ENT_QUOTES, 'UTF-8') . '" value="' . $targetId . '">'
            . '<input type="hidden" name="reaction_type" value="' . htmlspecialchars($type, ENT_QUOTES, 'UTF-8') . '">'
            . '<button type="submit" class="community-reaction-option' . ($currentReaction === $type ? ' selected' : '')
            . '" aria-label="' . htmlspecialchars($reaction['label'], ENT_QUOTES, 'UTF-8') . '">'
            . $reaction['emoji'] . '<span>' . $count . '</span></button></form>';
    }
    $markup .= '</div></details>';

    return $markup;
}

function render_community_profile_content(int $profileUserId, bool $isOwner): array
{
    $pdo = get_db();
    $viewer = current_user();
    if (
        !$isOwner
        && $viewer
        && community_users_blocked($pdo, (int) $viewer['id'], $profileUserId)
    ) {
        $blockedMessage = '<div class="profile-empty-state">Posts and photos are unavailable.</div>';
        return ['posts' => $blockedMessage, 'photos' => $blockedMessage];
    }

    $visibilityFilter = $isOwner
        ? "(p.visibility = 'public' OR p.visibility = 'private')"
        : "p.visibility = 'public' AND p.is_anonymous = 0";
    $postsQuery = $pdo->prepare(
        "SELECT p.id, p.user_id, p.content, p.is_anonymous, p.display_name_snapshot,
                p.image_path, p.image_mime, p.video_path, p.video_mime, p.visibility,
                p.created_at, p.updated_at, u.first_name, u.last_name, u.profile_photo_path,
                (SELECT COUNT(*) FROM community_post_reactions r WHERE r.post_id = p.id) AS reaction_count,
                (SELECT COUNT(*) FROM community_comments c
                 WHERE c.post_id = p.id AND c.is_removed = 0) AS comment_count
         FROM community_posts p
         INNER JOIN users u ON u.id = p.user_id
         WHERE p.user_id = ? AND p.is_removed = 0 AND {$visibilityFilter}
         ORDER BY p.created_at DESC, p.id DESC
         LIMIT 20"
    );
    $postsQuery->execute([$profileUserId]);
    $posts = $postsQuery->fetchAll();
    $postMarkup = '';
    $photoMarkup = '';

    foreach ($posts as $post) {
        $postId = (int) $post['id'];
        $anonymous = (int) $post['is_anonymous'] === 1;
        $author = $anonymous
            ? (string) $post['display_name_snapshot']
            : trim((string) $post['first_name'] . ' ' . (string) $post['last_name']);
        $authorMarkup = htmlspecialchars($author, ENT_QUOTES, 'UTF-8');
        if ($anonymous) {
            $avatarMarkup = '<span class="profile-timeline-avatar anonymous-avatar"><i class="bi bi-incognito"></i></span>';
            $postBadge = '<span class="profile-post-badge">Anonymous</span>';
        } elseif (!empty($post['profile_photo_path'])) {
            $avatarUrl = app_base_path() . '/index.php?' . http_build_query([
                'page' => 'student-profile-photo',
                'user_id' => (int) $post['user_id'],
            ]);
            $avatarMarkup = '<img class="profile-timeline-avatar" src="' . htmlspecialchars($avatarUrl, ENT_QUOTES, 'UTF-8') . '" alt="">';
            $postBadge = '';
        } else {
            $avatarMarkup = '<span class="profile-timeline-avatar profile-timeline-avatar-fallback">'
                . htmlspecialchars(strtoupper(substr((string) $post['first_name'], 0, 1)), ENT_QUOTES, 'UTF-8')
                . '</span>';
            $postBadge = '';
        }

        $postUrl = app_base_path() . '/index.php?' . http_build_query([
            'page' => 'community',
            'post_id' => $postId,
        ]) . '#community-post-' . $postId;
        $mediaMarkup = '';
        if (!empty($post['image_path']) && !empty($post['image_mime'])) {
            $mediaMarkup .= '<img class="profile-timeline-image" src="' . htmlspecialchars(
                app_base_path() . '/index.php?' . http_build_query([
                    'page' => 'community-image',
                    'id' => $postId,
                ]),
                ENT_QUOTES,
                'UTF-8'
            ) . '" alt="Image attached to post">';
            $photoMarkup .= '<a class="profile-photo-tile" href="' . htmlspecialchars($postUrl, ENT_QUOTES, 'UTF-8')
                . '"><img src="' . htmlspecialchars(
                    app_base_path() . '/index.php?' . http_build_query([
                        'page' => 'community-image',
                        'id' => $postId,
                    ]),
                    ENT_QUOTES,
                    'UTF-8'
                ) . '" alt="Post photo"></a>';
        }
        if (!empty($post['video_path']) && !empty($post['video_mime'])) {
            $mediaMarkup .= '<video class="profile-timeline-video" controls preload="metadata"><source src="'
                . htmlspecialchars(app_base_path() . '/index.php?' . http_build_query([
                    'page' => 'community-video',
                    'id' => $postId,
                ]), ENT_QUOTES, 'UTF-8')
                . '" type="' . htmlspecialchars((string) $post['video_mime'], ENT_QUOTES, 'UTF-8')
                . '">Your browser does not support embedded video.</video>';
        }
        $visibility = $post['visibility'] === 'private'
            ? '<span class="profile-post-badge"><i class="bi bi-lock-fill me-1"></i>Only me</span>'
            : '';
        $postMarkup .= '<article class="profile-timeline-card"><header class="profile-timeline-header">' . $avatarMarkup
            . '<div><strong>' . $authorMarkup . '</strong><small>' . htmlspecialchars((string) $post['created_at'], ENT_QUOTES, 'UTF-8')
            . ((string) $post['updated_at'] !== (string) $post['created_at'] ? ' · edited' : '') . '</small></div>'
            . $postBadge . $visibility . '</header><div class="profile-timeline-copy">'
            . nl2br(htmlspecialchars((string) $post['content'], ENT_QUOTES, 'UTF-8')) . '</div>' . $mediaMarkup
            . '<footer class="profile-timeline-footer"><span>' . (int) $post['reaction_count'] . ' reactions · '
            . (int) $post['comment_count'] . ' comments</span><a href="' . htmlspecialchars($postUrl, ENT_QUOTES, 'UTF-8')
            . '">View and interact</a></footer></article>';
    }

    if ($postMarkup === '') {
        $postMarkup = '<div class="profile-empty-state">No posts to show yet.</div>';
    }
    if ($photoMarkup === '') {
        $photoMarkup = '<div class="profile-empty-state">No photos to show yet.</div>';
    }

    return ['posts' => $postMarkup, 'photos' => $photoMarkup];
}

function render_community_feed(): string
{
    $user = community_member();
    $pdo = get_db();
    $profile = community_profile((int) $user['id']);
    $page = max(1, min(100000, (int) ($_GET['feed_page'] ?? 1)));
    $search = trim((string) ($_GET['search'] ?? ''));
    if (strlen($search) > 100) {
        $search = substr($search, 0, 100);
    }
    $where = "p.is_removed = 0
        AND (p.visibility = 'public' OR p.user_id = ?)
        AND NOT EXISTS (
            SELECT 1 FROM community_user_relations rel
            WHERE (rel.owner_user_id = ? AND rel.target_user_id = p.user_id)
               OR (rel.relation_type = 'block' AND rel.owner_user_id = p.user_id AND rel.target_user_id = ?)
        )";
    $params = [(int) $user['id'], (int) $user['id'], (int) $user['id']];
    $sharedPostId = filter_var($_GET['post_id'] ?? null, FILTER_VALIDATE_INT);
    if ($sharedPostId && $sharedPostId > 0) {
        $where .= ' AND p.id = ?';
        $params[] = $sharedPostId;
        $page = 1;
    }
    if ($search !== '') {
        $where .= ' AND p.content LIKE ?';
        $params[] = '%' . $search . '%';
    }
    $fetch = $pdo->prepare(
        "SELECT p.id, p.user_id, p.content, p.is_anonymous, p.display_name_snapshot, p.image_path, p.image_mime,
                p.video_path, p.video_mime, p.visibility, p.created_at, p.updated_at,
                u.first_name, u.last_name, u.role, u.profile_photo_path,
                cp.anonymous_avatar_path AS author_anonymous_avatar_path
         FROM community_posts p
         INNER JOIN users u ON u.id = p.user_id
         LEFT JOIN community_profiles cp ON cp.user_id = p.user_id
         WHERE {$where}
           AND (u.role = 'student' OR (u.role = 'tf_student' AND u.approval_status = 'approved'))
           AND u.approval_status <> 'suspended'
         ORDER BY p.created_at DESC, p.id DESC
         LIMIT 20 OFFSET " . (($page - 1) * 20)
    );
    $fetch->execute($params);
    $posts = $fetch->fetchAll();
    $postIds = array_map(static function (array $post): int {
        return (int) $post['id'];
    }, $posts);
    $commentsByPost = [];
    $reactionCounts = [];
    $myReactions = [];
    if ($postIds !== []) {
        $marks = implode(',', array_fill(0, count($postIds), '?'));
        $commentQuery = $pdo->prepare(
            "SELECT c.id, c.post_id, c.user_id, c.parent_comment_id, c.content, c.is_anonymous,
                    c.display_name_snapshot, c.created_at, c.updated_at, u.first_name, u.last_name
             FROM community_comments c
             INNER JOIN users u ON u.id = c.user_id
             WHERE c.post_id IN ({$marks}) AND c.is_removed = 0
             ORDER BY c.created_at ASC, c.id ASC"
        );
        $commentQuery->execute($postIds);
        foreach ($commentQuery->fetchAll() as $comment) {
            $commentsByPost[(int) $comment['post_id']][] = $comment;
        }
        $counts = $pdo->prepare(
            "SELECT post_id, reaction_type, COUNT(*) AS reaction_count FROM community_post_reactions
             WHERE post_id IN ({$marks}) GROUP BY post_id, reaction_type"
        );
        $counts->execute($postIds);
        foreach ($counts->fetchAll() as $count) {
            $reactionCounts[(int) $count['post_id']][(string) $count['reaction_type']] = (int) $count['reaction_count'];
        }
        $likes = $pdo->prepare(
            "SELECT post_id, reaction_type FROM community_post_reactions WHERE user_id = ? AND post_id IN ({$marks})"
        );
        $likes->execute(array_merge([(int) $user['id']], $postIds));
        foreach ($likes->fetchAll() as $like) {
            $myReactions[(int) $like['post_id']] = (string) $like['reaction_type'];
        }
    }
    $commentIds = [];
    foreach ($commentsByPost as $postComments) {
        foreach ($postComments as $comment) {
            $commentIds[] = (int) $comment['id'];
        }
    }
    $commentReactionCounts = [];
    $myCommentReactions = [];
    if ($commentIds !== []) {
        $commentMarks = implode(',', array_fill(0, count($commentIds), '?'));
        $commentCounts = $pdo->prepare(
            "SELECT comment_id, reaction_type, COUNT(*) AS reaction_count FROM community_comment_reactions
             WHERE comment_id IN ({$commentMarks}) GROUP BY comment_id, reaction_type"
        );
        $commentCounts->execute($commentIds);
        foreach ($commentCounts->fetchAll() as $count) {
            $commentReactionCounts[(int) $count['comment_id']][(string) $count['reaction_type']] = (int) $count['reaction_count'];
        }
        $commentLikes = $pdo->prepare(
            "SELECT comment_id, reaction_type FROM community_comment_reactions WHERE user_id = ? AND comment_id IN ({$commentMarks})"
        );
        $commentLikes->execute(array_merge([(int) $user['id']], $commentIds));
        foreach ($commentLikes->fetchAll() as $like) {
            $myCommentReactions[(int) $like['comment_id']] = (string) $like['reaction_type'];
        }
    }

    $csrf = htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8');
    $name = htmlspecialchars((string) $profile['anonymous_name'], ENT_QUOTES, 'UTF-8');
    $anonymousEnabled = (int) $profile['anonymous_enabled'] === 1;
    $memberName = htmlspecialchars(trim((string) $user['first_name'] . ' ' . (string) $user['last_name']), ENT_QUOTES, 'UTF-8');
    $profileAvatarUrl = !empty($user['profile_photo_path'])
        ? app_base_path() . '/index.php?page=profile-photo'
        : '';
    $anonymousAvatarUrl = !empty($profile['anonymous_avatar_path'])
        ? app_base_path() . '/index.php?page=community-own-avatar'
        : '';
    $feed = '<section class="community-page"><div class="community-heading"><div><span class="eyebrow">Student community</span><h1>Community feed</h1><p>Share ideas and connect with students. Your anonymous identity stays separate from your account in public posts.</p></div><a class="btn btn-outline-primary" href="/IT_support/index.php?page=community-settings"><i class="bi bi-incognito me-1"></i>Anonymous settings</a></div>';
    $composerAvatar = $profileAvatarUrl !== ''
        ? '<img class="community-avatar-photo" src="' . htmlspecialchars($profileAvatarUrl, ENT_QUOTES, 'UTF-8') . '" alt="">'
        : '<i class="bi bi-person-circle"></i>';
    $feed .= '<section class="community-composer" data-community-composer><div class="community-avatar" data-community-avatar data-profile-avatar-url="' . htmlspecialchars($profileAvatarUrl, ENT_QUOTES, 'UTF-8') . '" data-anonymous-avatar-url="' . htmlspecialchars($anonymousAvatarUrl, ENT_QUOTES, 'UTF-8') . '" aria-hidden="true">' . $composerAvatar . '</div><div class="community-composer-main"><strong data-community-display-name data-profile-name="' . $memberName . '" data-anonymous-name="' . $name . '">' . $memberName . '</strong><form method="post" enctype="multipart/form-data"><input type="hidden" name="action" value="community_create_post"><input type="hidden" name="csrf_token" value="' . $csrf . '"><textarea class="form-control" name="content" rows="3" maxlength="5000" placeholder="What would you like to share?" required></textarea><div class="community-composer-controls"><div class="community-composer-options"><label><input type="checkbox" name="is_anonymous" value="1" data-community-anonymous-toggle' . ($anonymousEnabled ? '' : ' disabled') . '> Post anonymously as <span>' . $name . '</span></label><label>Visibility <select class="form-select form-select-sm community-visibility" name="visibility"><option value="public">Public — all community members</option><option value="private">Only me</option></select></label><label class="community-image-select"><i class="bi bi-image me-1"></i>Add photo<input type="file" name="image" accept="image/jpeg,image/png,image/webp"></label><label class="community-image-select"><i class="bi bi-camera-video me-1"></i>Add video<input type="file" name="video" accept="video/mp4,video/webm"></label></div><button class="btn btn-primary" type="submit"><i class="bi bi-send me-1"></i>Post</button></div><small class="form-text">Attach one JPG, PNG, or WebP image (5 MB), or MP4/WebM video (25 MB).</small></form></div></section>';
    $feed .= '<form method="get" class="community-search"><input type="hidden" name="page" value="community"><label class="visually-hidden" for="community-search">Search posts</label><input class="form-control" id="community-search" name="search" value="' . htmlspecialchars($search, ENT_QUOTES, 'UTF-8') . '" maxlength="100" placeholder="Search community posts"><button class="btn btn-outline-secondary" type="submit"><i class="bi bi-search"></i><span class="visually-hidden">Search</span></button></form>';
    $feed .= '<details class="community-guidelines"><summary>Community guidelines</summary><ul><li>Be respectful and constructive when posting or replying.</li><li>Do not share another person’s private information or impersonate others.</li><li>Threats, harassment, and illegal content may be removed and reported to moderators.</li><li>Use the report option for content that needs review.</li></ul></details>';

    foreach ($posts as $post) {
        $postId = (int) $post['id'];
        $isAnonymous = (int) $post['is_anonymous'] === 1;
        $author = $isAnonymous
            ? (string) $post['display_name_snapshot']
            : trim((string) $post['first_name'] . ' ' . (string) $post['last_name']);
        $escapedAuthor = htmlspecialchars($author, ENT_QUOTES, 'UTF-8');
        if ($isAnonymous && !empty($post['author_anonymous_avatar_path'])) {
            $authorAvatar = '<img class="community-avatar" src="/IT_support/index.php?page=community-avatar&amp;id=' . $postId . '" alt="Anonymous avatar">';
        } elseif ($isAnonymous) {
            $authorAvatar = '<span class="community-avatar anonymous-avatar" aria-label="Anonymous avatar"><i class="bi bi-incognito"></i></span>';
        } elseif (!empty($post['profile_photo_path'])) {
            $authorAvatar = '<img class="community-avatar" src="/IT_support/index.php?page=student-profile-photo&amp;user_id=' . (int) $post['user_id'] . '" alt="">';
        } else {
            $authorAvatar = '<span class="community-avatar" aria-hidden="true">' . htmlspecialchars(strtoupper(substr((string) $post['first_name'], 0, 1)), ENT_QUOTES, 'UTF-8') . '</span>';
        }
        $feed .= '<article class="community-post" id="community-post-' . $postId . '"><header class="community-post-header">' . $authorAvatar . '<div><strong>' . $escapedAuthor . '</strong><small>' . htmlspecialchars((string) $post['created_at'], ENT_QUOTES, 'UTF-8')
            . ((string) $post['updated_at'] !== (string) $post['created_at'] ? ' · edited' : '') . '</small></div><details class="community-post-menu"><summary aria-label="Post options"><i class="bi bi-three-dots"></i></summary><div class="community-menu-content">';
        if ((int) $post['user_id'] === (int) $user['id']) {
            $feed .= '<details><summary>Edit post</summary><form method="post"><input type="hidden" name="action" value="community_edit_post"><input type="hidden" name="csrf_token" value="' . $csrf . '"><input type="hidden" name="post_id" value="' . $postId . '"><textarea class="form-control" name="content" maxlength="5000" required>' . htmlspecialchars((string) $post['content'], ENT_QUOTES, 'UTF-8') . '</textarea><button class="btn btn-sm btn-primary mt-2">Save changes</button></form></details>'
                . community_form('community_delete_post', ['post_id' => $postId], 'Delete post');
        } else {
            $feed .= '<details><summary>Report post</summary><form method="post"><input type="hidden" name="action" value="community_report"><input type="hidden" name="csrf_token" value="' . $csrf . '"><input type="hidden" name="target_kind" value="post"><input type="hidden" name="target_id" value="' . $postId . '"><input class="form-control form-control-sm" name="reason" maxlength="500" placeholder="Why are you reporting this?" required><button class="btn btn-sm btn-outline-danger mt-2">Send report</button></form></details>';
            if (!$isAnonymous) {
                $feed .= community_form(
                    'community_set_relation',
                    ['target_user_id' => (int) $post['user_id'], 'relation_type' => 'mute'],
                    'Mute posts'
                );
                $feed .= community_form(
                    'community_set_relation',
                    ['target_user_id' => (int) $post['user_id'], 'relation_type' => 'block'],
                    'Block user'
                );
            }
        }
        $feed .= '</div></details></header><div class="community-post-content">' . nl2br(htmlspecialchars((string) $post['content'], ENT_QUOTES, 'UTF-8')) . '</div>';
        if (!empty($post['image_path']) && !empty($post['image_mime'])) {
            $feed .= '<img class="community-post-image" src="/IT_support/index.php?page=community-image&amp;id=' . $postId . '" alt="Image attached to community post">';
        }
        if (!empty($post['video_path']) && !empty($post['video_mime'])) {
            $videoMime = htmlspecialchars((string) $post['video_mime'], ENT_QUOTES, 'UTF-8');
            $feed .= '<video class="community-post-video" controls preload="metadata"><source src="/IT_support/index.php?page=community-video&amp;id='
                . $postId . '" type="' . $videoMime . '">Your browser does not support embedded video.</video>';
        }
        $totalReactions = array_sum($reactionCounts[$postId] ?? []);
        $feed .= '<div class="community-post-stats"><span>' . $totalReactions . ' reactions</span><span>' . count($commentsByPost[$postId] ?? []) . ' comments</span><span>' . ($post['visibility'] === 'private' ? 'Only me' : 'Public') . '</span></div><div class="community-post-actions">'
            . community_render_reaction_picker('community_toggle_reaction', 'post_id', $postId, $reactionCounts[$postId] ?? [], $myReactions[$postId] ?? null)
            . '<a href="#community-comments-' . $postId . '"><i class="bi bi-chat"></i> Comment</a>';
        if ($post['visibility'] === 'public') {
            $shareUrl = app_base_path() . '/index.php?page=community&post_id=' . $postId . '#community-post-' . $postId;
            $feed .= '<button class="community-share-button" type="button" data-community-share data-share-url="'
                . htmlspecialchars($shareUrl, ENT_QUOTES, 'UTF-8') . '"><i class="bi bi-share"></i> Share</button>';
        }
        $feed .= '</div><section class="community-comments" id="community-comments-' . $postId . '">';
        foreach ($commentsByPost[$postId] ?? [] as $comment) {
            $commentId = (int) $comment['id'];
            $commentIsAnonymous = (int) $comment['is_anonymous'] === 1;
            $commentAuthor = $commentIsAnonymous
                ? (string) $comment['display_name_snapshot']
                : trim((string) $comment['first_name'] . ' ' . (string) $comment['last_name']);
            $feed .= '<article class="community-comment' . (!empty($comment['parent_comment_id']) ? ' community-reply' : '') . '"><div><strong>' . htmlspecialchars($commentAuthor, ENT_QUOTES, 'UTF-8') . '</strong> <small>' . htmlspecialchars((string) $comment['created_at'], ENT_QUOTES, 'UTF-8') . '</small></div><p>' . nl2br(htmlspecialchars((string) $comment['content'], ENT_QUOTES, 'UTF-8')) . '</p>'
                . community_render_reaction_picker('community_toggle_comment_reaction', 'comment_id', $commentId, $commentReactionCounts[$commentId] ?? [], $myCommentReactions[$commentId] ?? null);
            if ((int) $comment['user_id'] === (int) $user['id']) {
                $feed .= '<details class="community-comment-edit"><summary>Edit</summary><form method="post"><input type="hidden" name="action" value="community_edit_comment"><input type="hidden" name="csrf_token" value="' . $csrf . '"><input type="hidden" name="comment_id" value="' . $commentId . '"><textarea class="form-control form-control-sm" name="content" maxlength="2000" required>' . htmlspecialchars((string) $comment['content'], ENT_QUOTES, 'UTF-8') . '</textarea><button class="btn btn-sm btn-primary mt-1">Save</button></form></details>'
                    . community_form('community_delete_comment', ['comment_id' => $commentId], 'Delete');
            } else {
                $feed .= '<details class="community-comment-edit"><summary>Report</summary><form method="post"><input type="hidden" name="action" value="community_report"><input type="hidden" name="csrf_token" value="' . $csrf . '"><input type="hidden" name="target_kind" value="comment"><input type="hidden" name="target_id" value="' . $commentId . '"><input class="form-control form-control-sm" name="reason" maxlength="500" placeholder="Report reason" required><button class="btn btn-sm btn-outline-danger mt-1">Send</button></form></details>';
            }
            if (empty($comment['parent_comment_id'])) {
                $feed .= '<details class="community-comment-edit"><summary>Reply</summary><form method="post"><input type="hidden" name="action" value="community_add_comment"><input type="hidden" name="csrf_token" value="' . $csrf . '"><input type="hidden" name="post_id" value="' . $postId . '"><input type="hidden" name="parent_comment_id" value="' . $commentId . '"><textarea class="form-control form-control-sm" name="content" maxlength="2000" placeholder="Write a reply" required></textarea><label class="small"><input type="checkbox" name="is_anonymous" value="1"' . ($anonymousEnabled ? '' : ' disabled') . '> Reply anonymously</label><button class="btn btn-sm btn-primary mt-1">Reply</button></form></details>';
            }
            $feed .= '</article>';
        }
        $feed .= '<form method="post" class="community-comment-form"><input type="hidden" name="action" value="community_add_comment"><input type="hidden" name="csrf_token" value="' . $csrf . '"><input type="hidden" name="post_id" value="' . $postId . '"><textarea class="form-control form-control-sm" name="content" maxlength="2000" placeholder="Write a comment..." required></textarea><label class="small"><input type="checkbox" name="is_anonymous" value="1"' . ($anonymousEnabled ? '' : ' disabled') . '> Comment anonymously</label><button class="btn btn-sm btn-primary">Comment</button></form></section></article>';
    }
    if ($posts === []) {
        $feed .= '<div class="community-empty"><i class="bi bi-chat-square-heart"></i><h2>No posts yet</h2><p>Start the conversation or try another search.</p></div>';
    }
    $feed .= '<nav class="community-pagination" aria-label="Community pages">'
        . ($page > 1 ? '<a class="btn btn-outline-secondary" href="/IT_support/index.php?page=community&amp;feed_page=' . ($page - 1) . '&amp;search=' . rawurlencode($search) . '">Newer posts</a>' : '')
        . (count($posts) === 20 ? '<a class="btn btn-outline-secondary" href="/IT_support/index.php?page=community&amp;feed_page=' . ($page + 1) . '&amp;search=' . rawurlencode($search) . '">Older posts</a>' : '')
        . '</nav></section>';

    return $feed;
}

function render_community_settings(): string
{
    $user = community_member();
    $profile = community_profile((int) $user['id']);
    $name = htmlspecialchars((string) $profile['anonymous_name'], ENT_QUOTES, 'UTF-8');
    $anonymousEnabled = (int) $profile['anonymous_enabled'] === 1;
    $csrf = htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8');
    $avatarPreview = !empty($profile['anonymous_avatar_path'])
        ? '<img class="community-avatar anonymous-avatar" src="/IT_support/index.php?page=community-own-avatar" alt="Your anonymous avatar">'
        : '<span class="community-avatar anonymous-avatar" aria-hidden="true"><i class="bi bi-incognito"></i></span>';
    $relationsQuery = get_db()->prepare(
        'SELECT r.target_user_id, r.relation_type, u.first_name, u.last_name
         FROM community_user_relations r
         JOIN users u ON u.id = r.target_user_id
         WHERE r.owner_user_id = ?
         ORDER BY r.relation_type, u.first_name, u.last_name'
    );
    $relationsQuery->execute([(int) $user['id']]);
    $relationRows = '';
    foreach ($relationsQuery->fetchAll() as $relation) {
        $relationLabel = $relation['relation_type'] === 'mute' ? 'Muted' : 'Blocked';
        $removeLabel = $relation['relation_type'] === 'mute' ? 'Unmute' : 'Unblock';
        $relationRows .= '<div class="community-suspended-user"><span>'
            . $relationLabel . ': ' . htmlspecialchars($relation['first_name'] . ' ' . $relation['last_name'], ENT_QUOTES, 'UTF-8')
            . '</span>' . community_form('community_remove_relation', ['target_user_id' => (int) $relation['target_user_id']], $removeLabel) . '</div>';
    }

    return '<section class="community-settings"><span class="eyebrow">Privacy controls</span><h1>Anonymous identity</h1><p>Your real account identity is kept on the server for ownership checks and is not included in public anonymous post or comment content.</p><div class="community-preview">' . $avatarPreview . '<div><small>Preview</small><strong>' . $name . '</strong><span>Anonymous student · no profile link</span></div></div><form method="post" enctype="multipart/form-data" class="card shadow-sm"><div class="card-body"><input type="hidden" name="action" value="community_save_settings"><input type="hidden" name="csrf_token" value="' . $csrf . '"><label class="form-label" for="anonymous-name">Anonymous display name</label><input class="form-control" id="anonymous-name" name="anonymous_name" value="' . $name . '" minlength="2" maxlength="40" required><div class="form-text">Names matching student accounts or reserved staff names are not allowed. Your changes apply to future posts and comments only.</div><label class="form-label mt-3" for="anonymous-avatar">Anonymous avatar</label><input class="form-control" id="anonymous-avatar" type="file" name="anonymous_avatar" accept="image/jpeg,image/png,image/webp"><div class="form-text">Optional JPG, PNG, or WebP image up to 5 MB.</div>' . (!empty($profile['anonymous_avatar_path']) ? '<div class="form-check mt-2"><input class="form-check-input" type="checkbox" id="reset-anonymous-avatar" name="reset_anonymous_avatar" value="1"><label class="form-check-label" for="reset-anonymous-avatar">Use the default anonymous avatar</label></div>' : '') . '<div class="form-check mt-3"><input class="form-check-input" type="checkbox" id="anonymous-enabled" name="anonymous_enabled" value="1"' . ($anonymousEnabled ? ' checked' : '') . '><label class="form-check-label" for="anonymous-enabled">Enable Anonymous Mode for posts, comments, and replies</label></div><button class="btn btn-primary mt-3" type="submit">Save settings</button></div></form><h2 class="mt-4">Muted and blocked accounts</h2>' . ($relationRows !== '' ? $relationRows : '<p>No accounts are muted or blocked.</p>') . '<a class="btn btn-link mt-3" href="/IT_support/index.php?page=community">Back to community feed</a></section>';
}

function render_community_moderation(): string
{
    require_admin();
    $pdo = get_db();
    $reports = $pdo->query(
        "SELECT r.id, r.post_id, r.comment_id, r.reason, r.status, r.identity_authorized_by, r.identity_authorized_at,
                r.created_at, p.content AS post_content, c.content AS comment_content
         FROM community_reports r
         LEFT JOIN community_posts p ON p.id = r.post_id
         LEFT JOIN community_comments c ON c.id = r.comment_id
         WHERE r.status = 'open'
         ORDER BY r.created_at ASC LIMIT 200"
    )->fetchAll();
    $rows = '';
    foreach ($reports as $report) {
        $reportId = (int) $report['id'];
        $targetType = $report['post_id'] !== null ? 'Post' : 'Comment';
        $targetContent = (string) ($report['post_content'] ?? $report['comment_content'] ?? '[content unavailable]');
        $rows .= '<article class="community-report"><div><span class="eyebrow">' . $targetType . ' report #' . $reportId . '</span><small>' . htmlspecialchars((string) $report['created_at'], ENT_QUOTES, 'UTF-8') . '</small></div><p class="community-report-content">' . nl2br(htmlspecialchars($targetContent, ENT_QUOTES, 'UTF-8')) . '</p><p><strong>Reason:</strong> ' . htmlspecialchars((string) $report['reason'], ENT_QUOTES, 'UTF-8') . '</p>';
        if (!empty($report['identity_authorized_at'])) {
            if ($report['post_id'] !== null) {
                $author = $pdo->prepare(
                    'SELECT u.id, u.first_name, u.last_name, u.email FROM community_posts p JOIN users u ON u.id = p.user_id WHERE p.id = ?'
                );
                $author->execute([(int) $report['post_id']]);
            } else {
                $author = $pdo->prepare(
                    'SELECT u.id, u.first_name, u.last_name, u.email FROM community_comments c JOIN users u ON u.id = c.user_id WHERE c.id = ?'
                );
                $author->execute([(int) $report['comment_id']]);
            }
            $identity = $author->fetch();
            if ($identity) {
                $rows .= '<div class="community-authorized-identity"><strong>Authorized identity access</strong>: '
                    . htmlspecialchars($identity['first_name'] . ' ' . $identity['last_name'] . ' (' . $identity['email'] . ')', ENT_QUOTES, 'UTF-8')
                    . '<small> Access authorized at ' . htmlspecialchars((string) $report['identity_authorized_at'], ENT_QUOTES, 'UTF-8') . '.</small></div>';
                $rows .= '<form method="post" class="community-moderation-form"><input type="hidden" name="action" value="community_suspend_user"><input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '"><input type="hidden" name="report_id" value="' . $reportId . '"><input class="form-control form-control-sm" name="suspension_reason" maxlength="500" placeholder="Reason to suspend this user" required><button class="btn btn-sm btn-outline-danger" type="submit">Suspend account</button></form>';
            }
        } else {
            $rows .= '<form method="post" class="community-moderation-form"><input type="hidden" name="action" value="community_authorize_identity"><input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '"><input type="hidden" name="report_id" value="' . $reportId . '"><input class="form-control form-control-sm" name="authorization_reason" minlength="15" maxlength="500" placeholder="Legitimate moderation purpose (15+ characters)" required><button class="btn btn-sm btn-outline-primary" type="submit">Authorize identity access</button></form>';
        }
        $rows .= community_form('community_moderate_remove', ['report_id' => $reportId], 'Remove content and resolve report', 'community-moderation-form');
        $rows .= '</article>';
    }
    $suspended = $pdo->query(
        "SELECT s.user_id, s.reason, s.suspended_at, u.first_name, u.last_name
         FROM community_suspensions s JOIN users u ON u.id = s.user_id ORDER BY s.suspended_at DESC"
    )->fetchAll();
    $suspensionRows = '';
    foreach ($suspended as $account) {
        $suspensionRows .= '<div class="community-suspended-user"><span>' . htmlspecialchars($account['first_name'] . ' ' . $account['last_name'], ENT_QUOTES, 'UTF-8')
            . ' — ' . htmlspecialchars((string) $account['reason'], ENT_QUOTES, 'UTF-8') . '</span>'
            . community_form('community_restore_user', ['user_id' => (int) $account['user_id']], 'Restore account') . '</div>';
    }

    return '<section class="community-moderation"><span class="eyebrow">Administrator tools</span><h1>Community moderation</h1><p>Anonymous identity is hidden unless an administrator records a legitimate moderation purpose. Identity access and account actions are audit logged.</p><h2>Open reports</h2>'
        . ($rows !== '' ? $rows : '<p class="community-empty">There are no open community reports.</p>')
        . '<h2 class="mt-4">Suspended accounts</h2>' . ($suspensionRows !== '' ? $suspensionRows : '<p>No accounts are currently suspended.</p>')
        . '<p class="small text-muted mt-4">Moderation history is retained in the application audit log.</p></section>';
}
