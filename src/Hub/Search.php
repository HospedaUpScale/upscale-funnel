<?php

namespace App\Hub;

use App\Auth\Access;
use PDO;

/**
 * Busca única do hub/v2 (Ctrl K): clientes, ofertas/páginas e pedidos, sempre no escopo de quem busca.
 * Telefone de comprador nunca sai inteiro (só DDD e os 4 últimos dígitos).
 */
final class Search
{
    public const PER_GROUP = 6;

    public function __construct(private PDO $pdo) {}

    public function run(array $auth, string $q): array
    {
        $q = trim(preg_replace('/\s+/u', ' ', $q) ?? '');
        $out = ['clientes' => [], 'paginas' => [], 'pedidos' => []];
        if (mb_strlen($q) < 2) {
            return $out;
        }
        $q = mb_substr($q, 0, 80);
        $like = '%' . strtr(mb_strtolower($q), ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';

        $out['clientes'] = $this->clients($auth, $like);
        $out['paginas'] = $this->pages($auth, $like);
        $out['pedidos'] = $this->orders($auth, $q);
        return $out;
    }

    private function scope(array $auth, string $col): array
    {
        return Access::scopeSql($this->pdo, $auth, $col);
    }

    private function clients(array $auth, string $like): array
    {
        [$scope, $p] = $this->scope($auth, 'w.id');
        if ($scope === '1=0') return [];
        $sql = "SELECT w.id, w.name, w.slug, w.custom_domain, w.status, w.type FROM workspaces w
                WHERE w.type <> 'super_admin' AND {$scope} AND (
                    LOWER(w.name) LIKE ? ESCAPE '!' OR LOWER(w.slug) LIKE ? ESCAPE '!' OR LOWER(COALESCE(w.custom_domain, '')) LIKE ? ESCAPE '!'
                    OR w.id IN (SELECT d.workspace_id FROM custom_domains d WHERE LOWER(d.domain) LIKE ? ESCAPE '!')
                ) ORDER BY w.name ASC LIMIT " . self::PER_GROUP;
        $rows = $this->query($sql, array_merge($p, [$like, $like, $like, $like]));
        return array_map(fn($r) => [
            'type' => 'cliente',
            'id' => (int) $r['id'],
            'title' => $r['name'],
            'sub' => trim(($r['custom_domain'] ?: $r['slug']) . ($r['status'] !== 'active' ? ' · suspenso' : '') . ($r['type'] === 'partner_whitelabel' ? ' · parceiro' : '')),
            'url' => '/hub/v2/cliente.html?ws=' . (int) $r['id'],
        ], $rows);
    }

    private function pages(array $auth, string $like): array
    {
        [$scope, $p] = $this->scope($auth, 'o.workspace_id');
        if ($scope === '1=0') return [];
        $items = [];
        $rows = $this->query("SELECT o.id, o.workspace_id, o.title, o.slug, o.offer_role, w.name AS ws_name FROM upsell_offers o
                INNER JOIN workspaces w ON w.id = o.workspace_id
                WHERE {$scope} AND (LOWER(o.title) LIKE ? ESCAPE '!' OR LOWER(COALESCE(o.slug, '')) LIKE ? ESCAPE '!')
                ORDER BY o.id DESC LIMIT " . self::PER_GROUP, array_merge($p, [$like, $like]));
        foreach ($rows as $r) {
            $role = ($r['offer_role'] ?? 'upsell') === 'downsell' ? 'Downsell' : 'Upsell';
            $items[] = [
                'type' => 'oferta',
                'id' => (int) $r['id'],
                'title' => $r['title'],
                'sub' => $role . ' · ' . $r['ws_name'],
                'url' => '/hub/v2/estudio.html?ws=' . (int) $r['workspace_id'] . '&offer=' . (int) $r['id'],
            ];
        }
        [$scope, $p] = $this->scope($auth, 'f.workspace_id');
        $rows = $this->query("SELECT f.id, f.workspace_id, f.name, f.slug, f.status, w.name AS ws_name FROM funnels f
                INNER JOIN workspaces w ON w.id = f.workspace_id
                WHERE {$scope} AND (LOWER(f.name) LIKE ? ESCAPE '!' OR LOWER(f.slug) LIKE ? ESCAPE '!')
                ORDER BY f.id DESC LIMIT " . self::PER_GROUP, array_merge($p, [$like, $like]));
        foreach ($rows as $r) {
            $items[] = [
                'type' => 'pagina',
                'id' => (int) $r['id'],
                'title' => $r['name'],
                'sub' => 'Página' . ($r['status'] === 'published' ? '' : ' (rascunho)') . ' · ' . $r['ws_name'],
                'url' => '/hub/v2/estudio.html?ws=' . (int) $r['workspace_id'] . '&page=' . (int) $r['id'],
            ];
        }
        return array_slice($items, 0, self::PER_GROUP);
    }

    private function orders(array $auth, string $q): array
    {
        $digits = preg_replace('/\D+/', '', $q) ?? '';
        $isOrderRef = preg_match('/\A#?\s*\d{1,12}\z/', $q) === 1;
        $looksPhone = strlen($digits) >= 8 && preg_match('/\A[\d\s()+.-]+\z/', $q) === 1;
        if (!$isOrderRef && !$looksPhone && !preg_match('/\A[\w-]{4,80}\z/', $q)) return [];

        [$scope, $p] = $this->scope($auth, 'o.workspace_id');
        if ($scope === '1=0') return [];

        $cond = [];
        $params = $p;
        if ($isOrderRef && strlen($digits) <= 10) {
            $cond[] = 'o.id = ?';
            $params[] = (int) $digits;
        }
        $cond[] = 'o.external_order_id = ?';
        $params[] = ltrim($q, '# ');
        if ($looksPhone) {
            $phoneExpr = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(c.phone, ''), ' ', ''), '-', ''), '(', ''), ')', ''), '+', ''), '.', '')";
            $cond[] = "{$phoneExpr} LIKE ?";
            $params[] = '%' . $digits . '%';
        }
        $sql = "SELECT o.id, o.workspace_id, o.status, o.total_amount, o.created_at, c.name AS customer_name, c.phone, w.name AS ws_name
                FROM orders o
                INNER JOIN workspaces w ON w.id = o.workspace_id
                LEFT JOIN customers c ON c.id = o.customer_id
                WHERE {$scope} AND (" . implode(' OR ', $cond) . ")
                ORDER BY o.id DESC LIMIT " . self::PER_GROUP;
        $rows = $this->query($sql, $params);
        $status = ['pending' => 'aguardando', 'paid' => 'pago', 'abandoned' => 'abandonado', 'expired' => 'expirado', 'refunded' => 'estornado'];
        return array_map(function ($r) use ($status) {
            $buyer = trim(explode(' ', trim((string) $r['customer_name']))[0] ?? '');
            $phone = self::maskPhone((string) $r['phone']);
            return [
                'type' => 'pedido',
                'id' => (int) $r['id'],
                'title' => 'Pedido #' . (int) $r['id'] . ' · R$ ' . number_format((float) $r['total_amount'], 2, ',', '.'),
                'sub' => implode(' · ', array_filter([$status[$r['status']] ?? $r['status'], $buyer, $phone, $r['ws_name']])),
                'status' => $r['status'],
                'url' => '/hub/v2/cliente.html?ws=' . (int) $r['workspace_id'] . '&tab=pedidos&order=' . (int) $r['id'],
            ];
        }, $rows);
    }

    /** (11) •••••-1234 — nunca o número inteiro. */
    public static function maskPhone(string $phone): string
    {
        $d = preg_replace('/\D+/', '', $phone) ?? '';
        if (strlen($d) > 11 && str_starts_with($d, '55')) $d = substr($d, 2);
        if (strlen($d) < 6) return '';
        $last = substr($d, -4);
        $ddd = strlen($d) >= 10 ? substr($d, 0, 2) : '';
        return ($ddd !== '' ? '(' . $ddd . ') ' : '') . '•••••-' . $last;
    }

    private function query(string $sql, array $params): array
    {
        try {
            $st = $this->pdo->prepare($sql);
            $st->execute($params);
            return $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            return []; // tabela/coluna ausente em banco antigo: grupo vazio, nunca erro
        }
    }
}
