<?php

namespace App\Support;

use App\Repositories\UserRepository;
use App\Repositories\WorkspaceRepository;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\HttpFactory;
use Http\Adapter\Guzzle7\Client as AsyncClient;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use PDO;
use Throwable;

final class SalePush
{
    public static function publicKey(): ?string
    {
        $public = getenv('PUSH_VAPID_PUBLIC_KEY') ?: '';
        $private = getenv('PUSH_VAPID_PRIVATE_KEY') ?: '';
        return preg_match('/\A[A-Za-z0-9_-]{87}\z/', $public) && preg_match('/\A[A-Za-z0-9_-]{43}\z/', $private) ? $public : null;
    }

    public static function allowedEndpoint(string $endpoint): bool
    {
        if (strlen($endpoint) > 2048 || !filter_var($endpoint, FILTER_VALIDATE_URL) ||
            str_contains($endpoint, '\\') || preg_match('/[\x00-\x20\x7f]/', $endpoint)) {
            return false;
        }
        $url = parse_url($endpoint);
        if (($url['scheme'] ?? '') !== 'https' || isset($url['port']) || isset($url['user']) || isset($url['pass']) || isset($url['fragment'])) {
            return false;
        }
        return (bool) preg_match(
            '/\A(?:fcm\.googleapis\.com|updates\.push\.services\.mozilla\.com|[a-z0-9.-]+\.push\.apple\.com|[a-z0-9.-]+\.notify\.windows\.com|push\.apple\.com)\z/i',
            $url['host'] ?? ''
        );
    }

    public static function eligible(array $memberships, int $workspaceId, array $ancestors, bool $hasAdminWorkspace): bool
    {
        foreach ($memberships as $membership) {
            $id = (int) $membership['workspace_id'];
            $role = $membership['membership_role'];
            if ($role === 'super_admin') {
                if ($membership['workspace_type'] === 'super_admin' || !$hasAdminWorkspace) {
                    return true;
                }
                continue;
            }
            if ($id === $workspaceId || ($role === 'partner_admin' && in_array($id, $ancestors, true))) {
                return true;
            }
        }
        return false;
    }

    private static function sender(string $public): WebPush
    {
        require_once dirname(__DIR__, 2) . '/vendor/autoload.php';
        $factory = new HttpFactory();
        $handler = HandlerStack::create();
        $handler->push(Middleware::retry(
            static fn ($retries, $request, $response, $error) => $retries === 0 &&
                ($error instanceof ConnectException || ($response && $response->getStatusCode() >= 500))
        ));
        $client = new Client(['handler' => $handler, 'allow_redirects' => false, 'connect_timeout' => 3, 'timeout' => 6]);
        return new WebPush(['VAPID' => [
            'subject' => 'mailto:admin@upscalefunnel.site',
            'publicKey' => $public,
            'privateKey' => getenv('PUSH_VAPID_PRIVATE_KEY'),
        ]], ['TTL' => 3600], $client, $factory, $factory, new AsyncClient($client));
    }

    public static function testDevice(array $subscription): bool
    {
        $payload = json_encode(['type' => 'upsell-paid', 'orderId' => 0, 'simulated' => true,
            'deviceTest' => true, 'amount' => 49.90], JSON_THROW_ON_ERROR);
        $sender = self::sender(self::publicKey());
        return $sender->sendOneNotification(Subscription::create($subscription), $payload)->isSuccess();
    }

    public static function send(PDO $pdo, int $orderId, int $workspaceId, float $amount, bool $simulated = false): void
    {
        $public = self::publicKey();
        if (!$public) {
            return;
        }
        try {
            $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            $insert = $driver === 'mysql' ? 'INSERT IGNORE' : 'INSERT OR IGNORE';
            $event = $pdo->prepare("$insert INTO sale_push_events (order_id, created_at) VALUES (?, ?)");
            $event->execute([$orderId, time()]);
            if (!$event->rowCount()) {
                return;
            }

            $admins = new UserRepository($pdo);
            $workspaces = new WorkspaceRepository($pdo);
            $ancestors = [];
            $workspace = $workspaces->findById($workspaceId);
            $saleWorkspace = $workspace?->name ?? "Workspace #{$workspaceId}";
            while ($workspace && $workspace->parentId && !in_array($workspace->parentId, $ancestors, true)) {
                $ancestors[] = $workspace->parentId;
                $workspace = $workspaces->findById($workspace->parentId);
            }

            $sender = self::sender($public);
            $hasAdminWorkspace = (bool) $admins->adminWorkspaceId();
            $recipients = [];
            $sale = ['type' => 'upsell-paid', 'orderId' => $orderId, 'simulated' => $simulated, 'amount' => $amount];
            $payload = json_encode($sale, JSON_THROW_ON_ERROR);
            $masterPayload = json_encode($sale + ['workspace' => $saleWorkspace], JSON_THROW_ON_ERROR);
            foreach ($pdo->query('SELECT user_id, subscription FROM sale_push_subscriptions WHERE user_id IN (SELECT DISTINCT user_id FROM workspace_memberships)')->fetchAll() as $device) {
                $userId = (int) $device['user_id'];
                if (!array_key_exists($userId, $recipients)) {
                    $memberships = $admins->activeMemberships($userId);
                    $global = array_filter($memberships, static fn ($m) => $m['membership_role'] === 'super_admin'
                        && ($m['workspace_type'] === 'super_admin' || !$hasAdminWorkspace));
                    $recipients[$userId] = $global ? $masterPayload :
                        (self::eligible($memberships, $workspaceId, $ancestors, $hasAdminWorkspace) ? $payload : null);
                }
                $details = json_decode($device['subscription'], true);
                if (!$recipients[$userId] || !self::allowedEndpoint($details['endpoint'] ?? '')) {
                    continue;
                }
                $sender->queueNotification(Subscription::create($details), $recipients[$userId]);
            }
            $sender->flushPooled(static function ($report) use ($pdo) {
                if ($report->isSubscriptionExpired()) {
                    $pdo->prepare('DELETE FROM sale_push_subscriptions WHERE endpoint_hash = ?')
                        ->execute([hash('sha256', $report->getEndpoint())]);
                }
            });
        } catch (Throwable $e) {
            error_log('Upscale sale push delivery failed');
        }
    }
}
