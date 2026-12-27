<?php
// Broadcaster API. Every action authorizes the signed-in user against the
// organization or channel it names; see server/app/Orgs.php for roles.
declare(strict_types=1);

require __DIR__ . '/../server/app/bootstrap.php';

Http::api(
    static function (string $action): array {
        $user = Auth::requireUser();
        return match ($action) {
            'overview' => ['orgs' => Orgs::forUser($user), 'channels' => Channels::listForUser($user)],
            'channel' => Studio::details($user, $_GET['id'] ?? null),
            default => throw new ApiError('Unknown action.', 404),
        };
    },
    static function (string $action, array $body): array {
        $user = Auth::requireUser();
        RateLimit::hit('studio:' . $user['id'], 600, 3600);
        return match ($action) {
            'create_org' => ['org' => Orgs::create($user, $body)],
            'add_member' => (array) Orgs::addMember($user, $body),
            'remove_member' => (array) Orgs::removeMember($user, $body),
            'create_channel' => ['channel' => Channels::create($user, $body)],
            'set_visibility' => (array) Channels::setVisibility($user, $body),
            'rotate_share_link' => (array) Channels::rotateShareLink($user, $body),
            'add_viewer' => (array) Channels::setViewer($user, $body, true),
            'remove_viewer' => (array) Channels::setViewer($user, $body, false),
            'add_video' => ['video' => Studio::addVideo($user, $body)],
            'save_programming' => Studio::saveProgramming($user, $body),
            'publish' => Studio::publish($user, $body),
            default => throw new ApiError('Unknown action.', 404),
        };
    },
);
