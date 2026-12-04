<?php

    declare(strict_types=1);

    /**
     * Standalone behavioral onboarding email sender for Ressonance Cloud.
     * Usage:
     *   php onboardings.php --dry-run
     *   php onboardings.php
     */

    $config = [
        'enabled'            => filter_var(getenv('ONBOARDING_EMAILS_ENABLED') ?: 'false', FILTER_VALIDATE_BOOLEAN),
        'starts_at'          => getenv('ONBOARDING_EMAILS_STARTS_AT') ?: null, // ex: '2026-12-01 00:00:00'
        'max_age_hours'      => 72,
        'min_delay_hours'    => 24,

        // MySQL (pode ser usuário READ-ONLY)
        'db_dsn'             => getenv('DB_DSN') ?: 'mysql:host=127.0.0.1;port=3306;dbname=laravel;charset=utf8mb4',
        'db_user'            => getenv('DB_USERNAME') ?: 'readonly',
        'db_pass'            => getenv('DB_PASSWORD') ?: '',

        // SQLite local para registrar envios (idempotência)
        'state_db'           => __DIR__ . '/onboarding_state.sqlite',

        // SendKit
        'sendkit_api_key'    => getenv('SENDKIT_API_KEY') ?: '',
        'from'               => getenv('MAIL_FROM') ?: 'Victor <victor@ressonance.com>',
        'reply_to'           => getenv('MAIL_REPLY_TO') ?: 'victor@ressonance.com',

        // URLs & Unsubscribe
        'spa_url'            => rtrim(getenv('APP_SPA_URL') ?: 'https://app.ressonance.com', '/'),
        'api_url'            => rtrim(getenv('APP_URL') ?: 'https://api.ressonance.com', '/'),
        'unsubscribe_secret' => getenv('ONBOARDING_UNSUBSCRIBE_SECRET') ?: '',
    ];

    $dryRun = in_array('--dry-run', $argv, true);

    if (! $dryRun && ! $config['enabled']) {
        echo "Onboarding emails disabled (ONBOARDING_EMAILS_ENABLED=false). Use --dry-run to preview.\n";
        exit(0);
    }

    if (! $dryRun && ($config['sendkit_api_key'] === '' || $config['unsubscribe_secret'] === '')) {
        fwrite(STDERR, "Missing SENDKIT_API_KEY or ONBOARDING_UNSUBSCRIBE_SECRET.\n");
        exit(1);
    }

    $mysql = new PDO($config['db_dsn'], $config['db_user'], $config['db_pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    $sqlite = new PDO('sqlite:' . $config['state_db'], null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    $sqlite->exec('
        CREATE TABLE IF NOT EXISTS onboarding_emails_sent (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            email_type TEXT NOT NULL,
            sent_at TEXT NOT NULL,
            UNIQUE(user_id, email_type)
        )
    ');

    $tz = new DateTimeZone('UTC');
    $now = new DateTimeImmutable('now', $tz);
    $oldest = $now->modify("-{$config['max_age_hours']} hours");
    if ($config['starts_at']) {
        $cutoff = new DateTimeImmutable($config['starts_at'], $tz);
        if ($cutoff > $oldest) {
            $oldest = $cutoff;
        }
    }
    $delayed = $now->modify("-{$config['min_delay_hours']} hours");

    $oldestStr = $oldest->format('Y-m-d H:i:s');
    $delayedStr = $delayed->format('Y-m-d H:i:s');

    $queries = [
        'welcome' => [
            'sql' => '
                SELECT id, name, email
                FROM users
                WHERE onboarding_emails_opt_out_at IS NULL
                  AND email_verified_at IS NOT NULL
                  AND email_verified_at >= :oldest
                ORDER BY id
            ',
            'params' => [':oldest' => $oldestStr],
        ],
        'verify_reminder' => [
            'sql' => '
                SELECT id, name, email
                FROM users
                WHERE onboarding_emails_opt_out_at IS NULL
                  AND email_verified_at IS NULL
                  AND created_at BETWEEN :oldest AND :delayed
                ORDER BY id
            ',
            'params' => [':oldest' => $oldestStr, ':delayed' => $delayedStr],
        ],
        'create_first_app' => [
            'sql' => '
                SELECT u.id, u.name, u.email
                FROM users u
                WHERE u.onboarding_emails_opt_out_at IS NULL
                  AND u.email_verified_at IS NOT NULL
                  AND u.email_verified_at BETWEEN :oldest AND :delayed
                  AND NOT EXISTS (
                      SELECT 1
                      FROM organization_user ou
                      INNER JOIN apps a ON a.organization_id = ou.organization_id
                      WHERE ou.user_id = u.id
                  )
                ORDER BY u.id
            ',
            'params' => [':oldest' => $oldestStr, ':delayed' => $delayedStr],
        ],
    ];

    $alreadySentStmt = $sqlite->prepare('SELECT 1 FROM onboarding_emails_sent WHERE user_id = ? AND email_type = ?');
    $claimStmt = $sqlite->prepare('INSERT INTO onboarding_emails_sent (user_id, email_type, sent_at) VALUES (?, ?, ?)');
    $releaseStmt = $sqlite->prepare('DELETE FROM onboarding_emails_sent WHERE user_id = ? AND email_type = ?');

    foreach ($queries as $type => $query) {
        $stmt = $mysql->prepare($query['sql']);
        $stmt->execute($query['params']);
        $users = $stmt->fetchAll();

        $count = 0;

        foreach ($users as $user) {
            $alreadySentStmt->execute([$user['id'], $type]);
            if ($alreadySentStmt->fetchColumn()) {
                continue;
            }

            if ($dryRun) {
                echo "[dry-run] {$type}: user #{$user['id']} {$user['email']}\n";
                $count++;
                continue;
            }

            try {
                $claimStmt->execute([$user['id'], $type, $now->format('Y-m-d H:i:s')]);
            } catch (PDOException) {
                continue; // já reivindicado por execução concorrente
            }

            try {
                $mail = buildEmail($type, $user, $config);
                sendViaSendKit($config, $user['email'], $mail);
                $count++;
            } catch (Throwable $e) {
                $releaseStmt->execute([$user['id'], $type]);
                fwrite(STDERR, "[error] {$type} user #{$user['id']}: {$e->getMessage()}\n");
            }
        }

        echo ($dryRun ? 'Would send ' : 'Sent ') . "{$type}: {$count}\n";
    }

    function buildEmail(string $type, array $user, array $config): array
    {
        $firstName = strtok((string) $user['name'], ' ') ?: 'there';
        $sig = hash_hmac('sha256', (string) $user['id'], $config['unsubscribe_secret']);
        $unsubscribeUrl = "{$config['api_url']}/onboarding/unsubscribe/{$user['id']}?sig={$sig}";
        $spaUrl = $config['spa_url'];

        $templates = [
            'welcome' => [
                'subject' => 'Welcome to Ressonance',
                'lines' => [
                    'Thanks for verifying your email and joining Ressonance.',
                    'The fastest way to get going: create your first app, grab the keys and connect your client over WebSocket. It takes about two
                    minutes.',
                    'Just reply to this email if you get stuck. I read everything.',
                ],
                'cta' => 'Open Ressonance',
            ],
            'verify_reminder' => [
                'subject' => 'Please verify your email',
                'lines' => [
                    'You created a Ressonance account yesterday but never verified your email, so you can’t create apps yet.',
                    'Log in and request a new verification link. It only takes a few seconds.',
                ],
                'cta' => 'Log in to verify',
            ],
            'create_first_app' => [
                'subject' => 'Create your first Ressonance app',
                'lines' => [
                    'I noticed you haven’t created an app yet.',
                    'An app gives you the key and secret to connect your backend and clients over WebSocket. Creating one takes under a minute.',
                    'If something is unclear or missing, reply and tell me. I’d like to fix it.',
                ],
                'cta' => 'Create an app',
            ],
        ];

        $tpl = $templates[$type];
        $safeName = htmlspecialchars($firstName, ENT_QUOTES, 'UTF-8');

        $text = "Hey {$firstName},\n\n"
            . implode("\n\n", $tpl['lines'])
            . "\n\n{$tpl['cta']}: {$spaUrl}\n\n"
            . "— Victor, co-founder of Ressonance\n\n"
            . "Unsubscribe: {$unsubscribeUrl}\n";

        $htmlLines = array_map(
            fn (string $l) => '<p>' . htmlspecialchars($l, ENT_QUOTES, 'UTF-8') . '</p>',
            $tpl['lines']
        );

        $html = '<div style="font-family:sans-serif;line-height:1.5;color:#111;max-width:560px">'
            . "<p>Hey {$safeName},</p>"
            . implode("\n", $htmlLines)
            . '<p><a href="' . htmlspecialchars($spaUrl, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($tpl['cta'], ENT_QUOTES, 'UTF-8') . '</a></p>'
            . '<p>— Victor, co-founder of Ressonance</p>'
            . '<p style="font-size:12px;color:#666;margin-top:24px">Don\'t want these? <a href="' . htmlspecialchars($unsubscribeUrl, ENT_QUOTES, 'UTF-8')
            . '">Unsubscribe</a>.</p>'
            . '</div>';

        return [
            'subject' => $tpl['subject'],
            'text' => $text,
            'html' => $html,
            'unsubscribe_url' => $unsubscribeUrl,
        ];
    }

    function sendViaSendKit(array $config, string $to, array $mail): void
    {
        $payload = json_encode([
            'from' => $config['from'],
            'to' => $to,
            'reply_to' => [$config['reply_to']],
            'subject' => $mail['subject'],
            'html' => $mail['html'],
            'text' => $mail['text'],
            'headers' => [
                'List-Unsubscribe' => "<{$mail['unsubscribe_url']}>",
                'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
            ],
        ], JSON_THROW_ON_ERROR);

        $ch = curl_init('https://api.sendkit.dev/emails');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $config['sendkit_api_key'],
                'Content-Type: application/json',
                'Accept: application/json',
            ],
            CURLOPT_POSTFIELDS => $payload,
        ]);

        $response = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($response === false || $status < 200 || $status >= 300) {
            throw new RuntimeException("SendKit HTTP {$status}: {$error} {$response}");
        }
    }
