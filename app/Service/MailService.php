<?php

declare(strict_types=1);

namespace Luna\Service;

use InvalidArgumentException;
use PDO;
use PHPMailer\PHPMailer\Exception as MailerException;
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use Throwable;

final class MailService
{
    public function __construct(private readonly PDO $db, private readonly int $organizationId, private readonly int $userId = 0)
    {
    }

    public function saveSettings(array $data): void
    {
        $transport = strtoupper((string) ($data['transport'] ?? 'DISABLED'));
        $encryption = strtoupper((string) ($data['encryption'] ?? 'TLS'));
        if (!in_array($transport, ['SMTP', 'SENDMAIL', 'DISABLED'], true) || !in_array($encryption, ['NONE', 'TLS', 'SMTPS'], true)) {
            throw new InvalidArgumentException('Configurazione e-mail non valida.');
        }
        $port = filter_var($data['port'] ?? match ($encryption) { 'SMTPS' => 465, 'NONE' => 25, default => 587 },
            FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        if ($port === false) throw new InvalidArgumentException('La porta SMTP deve essere compresa tra 1 e 65535.');
        $host = trim((string) ($data['host'] ?? ''));
        $reference = trim((string) ($data['secret_reference'] ?? ''));
        if ($reference !== '' && !preg_match('/\AENV:[A-Z][A-Z0-9_]{1,100}\z/', $reference)) {
            throw new InvalidArgumentException('Nel campo password inserisci solo un riferimento ENV, per esempio ENV:LUNA_SMTP_PASSWORD.');
        }
        if ($transport === 'SMTP') $host = $this->smtpHost($host);
        $this->db->prepare('INSERT INTO communication_settings (organization_id, transport, host, port, encryption, username, secret_reference, from_email, from_name, reply_to, tracking_base_url, tracking_enabled, max_attempts, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW()) ON DUPLICATE KEY UPDATE transport = VALUES(transport), host = VALUES(host), port = VALUES(port), encryption = VALUES(encryption), username = VALUES(username), secret_reference = VALUES(secret_reference), from_email = VALUES(from_email), from_name = VALUES(from_name), reply_to = VALUES(reply_to), tracking_base_url = VALUES(tracking_base_url), tracking_enabled = VALUES(tracking_enabled), max_attempts = VALUES(max_attempts), updated_at = NOW()')
            ->execute([$this->organizationId, $transport, $host ?: null, $port, $encryption, trim((string) ($data['username'] ?? '')) ?: null, $reference ?: null, $this->email($data['from_email'] ?? '', true), trim((string) ($data['from_name'] ?? '')) ?: null, $this->email($data['reply_to'] ?? '', true), rtrim(trim((string) ($data['tracking_base_url'] ?? '')), '/') ?: null, !empty($data['tracking_enabled']) ? 1 : 0, max(1, min(10, (int) ($data['max_attempts'] ?? 5)))]);
    }

    /** Returns a safe diagnostic on failure; null means that SMTP accepted the message. */
    public function sendTest(string $recipient): ?string
    {
        $recipient = $this->email($recipient);
        $settings = $this->one('SELECT * FROM communication_settings WHERE organization_id = ?', [$this->organizationId]);
        if (!$settings || $settings['transport'] !== 'SMTP') {
            throw new InvalidArgumentException('Salva e attiva il trasporto SMTP per questa azienda prima della prova.');
        }
        try {
            $mailer = $this->mailer($settings);
            $mailer->Timeout = 8;
            $mailer->getSMTPInstance()->Timelimit = 8;
            $mailer->addAddress($recipient);
            $mailer->Subject = 'Luna2 — prova configurazione SMTP';
            $mailer->Body = "Messaggio di prova inviato da Luna2. Non contiene documenti né dati aziendali.\n";
            $mailer->send();
        } catch (MailerException $exception) {
            return $this->safeError($exception);
        }
        return null;
    }

    public function queue(string $recipient, string $subject, string $html, ?int $documentId = null, array $attachments = []): int
    {
        $recipient = $this->email($recipient);
        if (trim($subject) === '' || trim($html) === '') {
            throw new InvalidArgumentException('Oggetto e contenuto e-mail sono obbligatori.');
        }
        if ($documentId !== null && !$this->one('SELECT id FROM documents WHERE id = ? AND organization_id = ?', [$documentId, $this->organizationId])) {
            throw new InvalidArgumentException('Documento da inviare non valido.');
        }
        $uuid = $this->uuid();
        $token = bin2hex(random_bytes(32));
        $this->db->prepare("INSERT INTO outbound_emails (organization_id, message_uuid, document_id, recipient, subject, html_body, text_body, attachment_json, tracking_token, status, attempts, next_attempt_at, created_by, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'QUEUED', 0, NOW(), ?, NOW(), NOW())")
            ->execute([$this->organizationId, $uuid, $documentId, $recipient, trim($subject), $html, trim(strip_tags($html)), json_encode($attachments, JSON_UNESCAPED_SLASHES), $token, $this->userId ?: null]);
        return (int) $this->db->lastInsertId();
    }

    public function processQueue(int $limit = 20): array
    {
        $settings = $this->one('SELECT * FROM communication_settings WHERE organization_id = ?', [$this->organizationId]);
        if (!$settings || $settings['transport'] === 'DISABLED') {
            return ['sent' => 0, 'failed' => 0, 'message' => 'Invio e-mail disattivato.'];
        }
        $sent = 0;
        $failed = 0;
        $messages = $this->all("SELECT * FROM outbound_emails WHERE organization_id = ? AND status IN ('QUEUED','RETRY') AND (next_attempt_at IS NULL OR next_attempt_at <= NOW()) ORDER BY id LIMIT " . max(1, min(100, $limit)), [$this->organizationId]);
        foreach ($messages as $message) {
            $claim = $this->db->prepare("UPDATE outbound_emails SET status = 'SENDING', attempts = attempts + 1, updated_at = NOW()
                WHERE id = ? AND organization_id = ? AND attempts = ? AND status IN ('QUEUED','RETRY') AND (next_attempt_at IS NULL OR next_attempt_at <= NOW())");
            $claim->execute([$message['id'], $this->organizationId, $message['attempts']]);
            if ($claim->rowCount() !== 1) {
                continue;
            }
            try {
                $mailer = $this->mailer($settings);
                $mailer->addAddress($message['recipient']);
                $mailer->Subject = $message['subject'];
                $html = $this->trackingHtml($message, $settings);
                $mailer->isHTML(true);
                $mailer->Body = $html;
                $mailer->AltBody = $message['text_body'] ?: strip_tags($html);
                foreach (json_decode((string) ($message['attachment_json'] ?? '[]'), true) ?: [] as $attachment) {
                    $path = realpath((string) ($attachment['path'] ?? ''));
                    $base = realpath(dirname(__DIR__, 2) . '/storage');
                    if ($path && $base && str_starts_with($path, $base . DIRECTORY_SEPARATOR) && is_file($path)) {
                        $mailer->addAttachment($path, (string) ($attachment['name'] ?? basename($path)));
                    }
                }
                $mailer->send();
                $this->db->prepare("UPDATE outbound_emails SET status = 'SENT', sent_at = NOW(), message_id = ?, error_message = NULL, updated_at = NOW() WHERE id = ?")
                    ->execute([$mailer->getLastMessageID() ?: null, $message['id']]);
                $sent++;
            } catch (Throwable $exception) {
                $attempts = (int) $message['attempts'] + 1;
                $status = $attempts >= (int) $settings['max_attempts'] ? 'FAILED' : 'RETRY';
                $delay = min(1440, 5 * (2 ** min(8, $attempts)));
                $this->db->prepare('UPDATE outbound_emails SET status = ?, next_attempt_at = DATE_ADD(NOW(), INTERVAL ? MINUTE), error_message = ?, updated_at = NOW() WHERE id = ? AND organization_id = ?')
                    ->execute([$status, $delay, $this->safeError($exception), $message['id'], $this->organizationId]);
                $failed++;
            }
        }
        return compact('sent', 'failed');
    }

    public function registerEvent(string $token, string $type, ?string $targetUrl, string $ip, string $userAgent): bool
    {
        $message = $this->one('SELECT id, organization_id FROM outbound_emails WHERE tracking_token = ?', [$token]);
        if (!$message || !in_array($type, ['OPEN', 'CLICK', 'DOWNLOAD'], true)) {
            return false;
        }
        $this->db->prepare('INSERT INTO email_events (organization_id, outbound_email_id, event_type, target_url, ip_hash, user_agent_hash, occurred_at) VALUES (?, ?, ?, ?, ?, ?, NOW())')
            ->execute([$message['organization_id'], $message['id'], $type, $targetUrl, hash('sha256', $ip), hash('sha256', $userAgent)]);
        return true;
    }

    private function trackingHtml(array $message, array $settings): string
    {
        $html = (string) $message['html_body'];
        $base = rtrim((string) ($settings['tracking_base_url'] ?? ''), '/');
        if (!(bool) $settings['tracking_enabled'] || $base === '' || !str_starts_with($base, 'https://')) {
            return $html;
        }
        $token = rawurlencode((string) $message['tracking_token']);
        $html = preg_replace_callback('/href=([' . "'\"" . '])(https:\/\/[^' . "'\"" . ']+)\1/i', static fn (array $match): string => 'href=' . $match[1] . $base . '/mail/c/' . $token . '?url=' . rawurlencode(html_entity_decode($match[2], ENT_QUOTES)) . $match[1], $html) ?? $html;
        return $html . '<img src="' . htmlspecialchars($base . '/mail/o/' . $token . '.gif', ENT_QUOTES) . '" alt="" width="1" height="1" style="display:none">';
    }

    private function mailer(array $settings): PHPMailer
    {
        $mailer = new PHPMailer(true);
        $mailer->CharSet = 'UTF-8';
        if ($settings['transport'] === 'SMTP') {
            $mailer->isSMTP();
            $mailer->Host = $this->smtpHost((string) $settings['host']);
            $mailer->Port = (int) $settings['port'];
            $mailer->SMTPAuth = !empty($settings['username']);
            $mailer->Username = (string) ($settings['username'] ?? '');
            if ($mailer->SMTPAuth) {
                if (empty($settings['secret_reference'])) {
                    throw new InvalidArgumentException('Manca il riferimento alla password SMTP, per esempio ENV:LUNA_SMTP_PASSWORD.');
                }
                $mailer->Password = SecretResolver::resolve($settings['secret_reference']);
            }
            $mailer->SMTPSecure = match ($settings['encryption']) {
                'SMTPS' => PHPMailer::ENCRYPTION_SMTPS,
                'TLS' => PHPMailer::ENCRYPTION_STARTTLS,
                'NONE' => '',
                default => throw new InvalidArgumentException('Modalità di cifratura SMTP non valida.'),
            };
            $mailer->SMTPAutoTLS = false;
            $mailer->SMTPDebug = SMTP::DEBUG_OFF;
            if ($mailer->SMTPSecure !== '' && !extension_loaded('openssl')) {
                throw new InvalidArgumentException('Apri le impostazioni PHP e abilita l’estensione OpenSSL per usare TLS.');
            }
        } else {
            $mailer->isSendmail();
        }
        $from = $this->email($settings['from_email'] ?? '');
        $mailer->setFrom($from, (string) ($settings['from_name'] ?? 'Luna2'));
        if (!empty($settings['reply_to'])) {
            $mailer->addReplyTo((string) $settings['reply_to']);
        }
        return $mailer;
    }

    private function smtpHost(string $host): string
    {
        // A host prefix would override the explicit mode in PHPMailer.
        $host = (string) preg_replace('#\A(?:ssl|tls)://#i', '', trim($host));
        if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            return '[' . trim($host, '[]') . ']';
        }
        if (!filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            throw new InvalidArgumentException('Indica un host SMTP valido, senza URL né numero di porta.');
        }
        return $host;
    }

    private function safeError(Throwable $exception): string
    {
        if ($exception instanceof InvalidArgumentException) return $exception->getMessage();
        if (!$exception instanceof MailerException) return 'Elaborazione e-mail non completata. Riprova o contatta l’amministratore.';
        $reason = strtolower($exception->getMessage());
        return match (true) {
            str_contains($reason, 'authenticate') => 'Autenticazione SMTP rifiutata. Verifica username, password o password applicativa e modalità di accesso richiesta dal provider.',
            str_contains($reason, 'starttls'), str_contains($reason, 'crypto'), str_contains($reason, 'certificate')
                => 'Connessione TLS SMTP non riuscita. Verifica cifratura, porta e certificato del server.',
            str_contains($reason, 'connect'), str_contains($reason, 'timed out')
                => 'Connessione al server SMTP non riuscita. Verifica host, porta, modalità di cifratura e raggiungibilità.',
            str_contains($reason, 'recipient'), str_contains($reason, 'from address')
                => 'Il server ha rifiutato mittente o destinatario. Verifica gli indirizzi e le autorizzazioni SMTP.',
            str_contains($reason, 'data not accepted') => 'Il server SMTP ha rifiutato il messaggio. Controlla le regole del provider.',
            default => 'Invio e-mail non riuscito. Verifica la configurazione e lo stato del provider.',
        };
    }

    private function email(mixed $value, bool $nullable = false): ?string
    {
        $email = mb_strtolower(trim((string) $value));
        if ($nullable && $email === '') {
            return null;
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Indirizzo e-mail non valido.');
        }
        return $email;
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    private function one(string $sql, array $params): array|false
    {
        $statement = $this->db->prepare($sql); $statement->execute($params); return $statement->fetch();
    }

    private function all(string $sql, array $params): array
    {
        $statement = $this->db->prepare($sql); $statement->execute($params); return $statement->fetchAll();
    }
}
