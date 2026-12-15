<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Clock;
use App\Services\Mail\ImapClient;
use App\Services\Mail\MailProcessor;
use App\Services\Templates;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestEnv;

/** Avisos de error de buzón: sin inundar la bandeja y sin campos de ticket vacíos. */
final class MailErrorAlertTest extends TestCase
{
    private function failingAccount(): int
    {
        $db = TestEnv::db();
        $now = Clock::nowDb();
        $address = 'caido-' . bin2hex(random_bytes(4)) . '@pruebas.test';
        // Puerto 1 en local: la conexión se rechaza al instante
        return $db->insert('email_accounts', [
            'name' => 'Caído', 'address' => $address, 'auth_type' => 'password',
            'imap_host' => '127.0.0.1', 'imap_port' => 1, 'imap_encryption' => 'starttls',
            'imap_username' => $address, 'imap_secret_enc' => TestEnv::app()->crypto()->encrypt('x'),
            'smtp_host' => 'smtp.invalid', 'smtp_username' => $address, 'unknown_sender_policy' => 'review',
            'active' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    private function poll(int $accId): void
    {
        $acc = TestEnv::db()->one('SELECT * FROM email_accounts WHERE id = ?', [$accId]);
        TestEnv::app()->make(MailProcessor::class)->poll($acc, microtime(true) + 10);
    }

    private function alerts(int $accId): int
    {
        return (int)TestEnv::db()->value(
            "SELECT COUNT(*) FROM notifications WHERE event_code = 'mail.error' AND user_id = ? AND dedup_key LIKE ?",
            [TestEnv::adminId(), 'mail.error.' . $accId . '.%']
        );
    }

    public function testUnFalloAisladoNoAvisaYUnoPersistenteAvisaUnaVezAlDia(): void
    {
        $id = $this->failingAccount();
        $this->poll($id);
        $this->assertNotNull(TestEnv::db()->value('SELECT last_error FROM email_accounts WHERE id = ?', [$id]));
        $this->assertSame(0, $this->alerts($id), 'Un fallo aislado no debe avisar');

        $this->poll($id);
        $this->assertSame(1, $this->alerts($id), 'Dos fallos seguidos avisan');

        $this->poll($id);
        $this->poll($id);
        $this->assertSame(1, $this->alerts($id), 'No más de un aviso al día por buzón');

        // Se recupera y vuelve a fallar el mismo día: sigue sin repetir
        TestEnv::db()->run('UPDATE email_accounts SET last_error = NULL WHERE id = ?', [$id]);
        $this->poll($id);
        $this->poll($id);
        $this->assertSame(1, $this->alerts($id));
    }

    public function testAvisoDeSistemaNoMuestraCamposDeTicket(): void
    {
        $msg = TestEnv::app()->make(Templates::class)->render('email', 'staff_system_notification', [
            'message' => "Error en el buzón soporte@pruebas.test\n\nEl servidor rechazó el token OAuth2.",
            'notice.title' => 'Error en el buzón soporte@pruebas.test',
            'notice.url' => 'https://incidencias.example/admin/correo',
        ]);
        $this->assertStringContainsString('Error en el buzón soporte@pruebas.test', $msg['subject']);
        $this->assertStringNotContainsString('[]', $msg['subject']);
        $this->assertStringNotContainsString('Ticket:', $msg['body']);
        $this->assertStringNotContainsString('Cliente:', $msg['body']);
        $this->assertStringContainsString('Abrir: https://incidencias.example/admin/correo', $msg['body']);
    }

    public function testRechazoXoauth2IncluyeRespuestaDelServidorYPista(): void
    {
        $err = ImapClient::xoauth2Failure('NO AUTHENTICATE failed.', base64_encode('{"status":"401","schemes":"Bearer"}'));
        $this->assertStringContainsString('AUTHENTICATE failed', $err);
        $this->assertStringContainsString('401', $err);
        $this->assertStringContainsString('IMAP.AccessAsApp', $err);
        $this->assertStringContainsString('el secreto es válido', $err);
    }
}
