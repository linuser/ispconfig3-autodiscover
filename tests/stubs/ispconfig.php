<?php

// Just enough of ISPConfig to run the remote function of the extension.

class remoting
{
    // Like ISPConfig: client logins pass here, per-record checks are up to the function
    protected function checkPerm($session_id, $function_name)
    {
        return true;
    }
}

final class StubDb
{
    private array $mail_domain = [
        'kunde.de' => ['domain' => 'kunde.de', 'server_id' => 1],
        'nurweiterleitung.de' => ['domain' => 'nurweiterleitung.de', 'server_id' => 1],
        // ISPConfig keeps alias domains as mail domains too (without mailboxes)
        'alias.de' => ['domain' => 'alias.de', 'server_id' => 1],
    ];
    private array $aliasdomain = ['@alias.de' => ['destination' => '@kunde.de']];
    private array $mail_user = [
        'custom@kunde.de' => ['login' => 'c-login'],
        'max@kunde.de' => ['login' => 'max@kunde.de'],
    ];

    public function queryOneRecord(string $sql, ...$p): ?array
    {
        return match (true) {
            str_contains($sql, 'FROM mail_domain') => $this->mail_domain[$p[0]] ?? null,
            str_contains($sql, 'FROM mail_forwarding') => $this->aliasdomain[$p[0]] ?? null,
            str_contains($sql, 'COUNT(*) AS cnt FROM mail_user') => ['cnt' => count(array_filter(
                array_keys($this->mail_user),
                fn($e) => str_ends_with($e, substr(stripcslashes($p[0]), 1)),
            ))],
            str_contains($sql, 'FROM mail_user') => $this->mail_user[$p[0]] ?? null,
            str_contains($sql, 'FROM server') => ['server_name' => 'server1'],
            default => throw new LogicException('unexpected query: ' . $sql),
        };
    }
}

final class StubGetconf
{
    public function get_server_config($server_id, $section): array
    {
        return ['hostname' => 'mx.hoster.tld'];
    }
}

final class StubApp
{
    public StubDb $db;
    public StubGetconf $getconf;

    public function __construct()
    {
        $this->db = new StubDb();
        $this->getconf = new StubGetconf();
    }

    public function uses($names): void
    {
    }
}

$GLOBALS['app'] = new StubApp();
$_SESSION = ['client_login' => 0];

require __DIR__ . '/../../autodiscover/interface/web/autodiscover/lib/classes/remote.d/autodiscover.inc.php';
