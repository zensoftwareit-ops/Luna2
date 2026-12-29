<?php

declare(strict_types=1);

namespace Luna\Controller;

use DomainException;
use Luna\Core\Auth;
use Luna\Service\OrganizationLogo;
use Luna\Service\OrganizationService;
use PDOException;
use Throwable;

final class PlatformController extends BaseController
{
    private const USER_ROLES = ['OWNER', 'ADMIN', 'MANAGER', 'OPERATOR', 'ACCOUNTANT', 'SALES', 'WAREHOUSE', 'HR', 'VIEWER'];

    public function index(): never
    {
        $isSuperuser = Auth::isSuperuser();
        if (!$isSuperuser) {
            $this->requireRoles(['OWNER', 'ADMIN']);
        }
        $organizations = $isSuperuser ? $this->organizations() : [];
        if ($isSuperuser && Auth::managedOrganizationId() <= 0 && $organizations !== []) {
            Auth::manageOrganization((int) $organizations[0]['id'], (string) $organizations[0]['business_name']);
        }

        $organization = null;
        $users = [];
        $organizationId = $isSuperuser ? Auth::managedOrganizationId() : Auth::homeOrganizationId();
        if ($organizationId > 0) {
            $statement = $this->db->prepare(
                'SELECT * FROM organizations WHERE id = ? AND active = 1'
            );
            $statement->execute([$organizationId]);
            $organization = $statement->fetch() ?: null;
            if ($organization) {
                $statement = $this->db->prepare(
                    "SELECT id, name, email, role, active, last_login_at, created_at
                     FROM users WHERE organization_id = ? AND role <> 'SUPERUSER' ORDER BY active DESC, name"
                );
                $statement->execute([(int) $organization['id']]);
                $users = $statement->fetchAll();
            }
        }

        $credentials = $_SESSION['generated_credentials'] ?? null;
        unset($_SESSION['generated_credentials']);
        $roles = self::USER_ROLES;
        $logos = $organization ? new OrganizationLogo($this->db, $organizationId) : null;
        $logoAvailable = $logos?->available() ?? false;
        $companyLogo = $logoAvailable ? $logos->preview() : null;
        $this->view->render('settings/company', compact('organizations', 'organization', 'users', 'credentials', 'roles', 'isSuperuser', 'logoAvailable', 'companyLogo') + [
            'title' => $isSuperuser ? 'Setup piattaforma' : 'Azienda e utenti',
        ]);
    }

    public function createCompany(): never
    {
        $this->requireSuperuser();
        if (trim((string) ($_POST['business_name'] ?? '')) === '') {
            $this->redirect('/settings/company', 'La ragione sociale è obbligatoria.', 'error');
        }

        try {
            $organizationId = (new OrganizationService($this->db))->create($_POST);
        } catch (PDOException $exception) {
            $message = str_contains(strtolower($exception->getMessage()), 'duplicate')
                ? 'Partita IVA o dati aziendali già presenti.'
                : 'Non è stato possibile creare l’azienda.';
            $this->redirect('/settings/company', $message, 'error');
        }

        $businessName = trim((string) $_POST['business_name']);
        Auth::manageOrganization($organizationId, $businessName);
        $this->audit('CREATE_ORGANIZATION', 'organization', $organizationId, ['business_name' => $businessName]);
        $this->redirect('/settings/company', 'Azienda creata. Ora puoi configurare moduli e utenti.');
    }

    public function selectCompany(string $id): never
    {
        $this->requireSuperuser();
        $statement = $this->db->prepare(
            'SELECT id, business_name FROM organizations WHERE id = ? AND id <> ? AND active = 1'
        );
        $statement->execute([(int) $id, Auth::homeOrganizationId()]);
        $organization = $statement->fetch();
        if (!$organization) {
            $this->redirect('/settings/company', 'Azienda non disponibile.', 'error');
        }

        Auth::manageOrganization((int) $organization['id'], (string) $organization['business_name']);
        $this->audit('SELECT_ORGANIZATION', 'organization', (int) $organization['id']);
        $this->redirect('/settings/company');
    }

    public function updateCompany(): never
    {
        $organizationId = $this->requireOrganizationAdministrator();
        try {
            (new OrganizationService($this->db))->update($organizationId, $_POST);
        } catch (PDOException|\InvalidArgumentException $exception) {
            $message = str_contains(strtolower($exception->getMessage()), 'duplicate')
                ? 'La partita IVA è già associata a un’altra azienda.'
                : $exception->getMessage();
            $this->redirect('/settings/company', $message, 'error');
        }
        $this->audit('UPDATE_ORGANIZATION', 'organization', $organizationId);
        $this->redirect('/settings/company', 'Dati aziendali aggiornati.');
    }

    public function saveLogo(): never
    {
        $organizationId = $this->requireOrganizationAdministrator();
        $logos = new OrganizationLogo($this->db, $organizationId);
        if (!$logos->available()) {
            $this->redirect('/settings/company#logo-aziendale', 'Aggiorna il database prima di configurare il logo.', 'error');
        }
        $file = $_FILES['logo'] ?? [];
        $path = $file['tmp_name'] ?? null;
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_string($path) || !is_uploaded_file($path)) {
            $this->redirect('/settings/company#logo-aziendale', 'Scegli un logo PNG o JPEG di massimo 2 MB.', 'error');
        }
        $bytes = file_get_contents($path, false, null, 0, OrganizationLogo::MAX_BYTES + 1);
        try {
            $logos->replace($bytes === false ? '' : $bytes);
        } catch (\InvalidArgumentException $exception) {
            $this->redirect('/settings/company#logo-aziendale', $exception->getMessage(), 'error');
        }
        $this->audit('SAVE_LOGO', 'organization', $organizationId);
        $this->redirect('/settings/company#logo-aziendale', 'Logo aziendale salvato.');
    }

    public function removeLogo(): never
    {
        $organizationId = $this->requireOrganizationAdministrator();
        $logos = new OrganizationLogo($this->db, $organizationId);
        if (!$logos->available()) {
            $this->redirect('/settings/company#logo-aziendale', 'Aggiorna il database prima di configurare il logo.', 'error');
        }
        $logos->remove();
        $this->audit('REMOVE_LOGO', 'organization', $organizationId);
        $this->redirect('/settings/company#logo-aziendale', 'Logo aziendale rimosso.');
    }

    public function createUser(): never
    {
        $organizationId = $this->requireOrganizationAdministrator();
        $name = trim((string) ($_POST['name'] ?? ''));
        $email = mb_strtolower(trim((string) ($_POST['email'] ?? '')));
        $role = (string) ($_POST['role'] ?? 'VIEWER');
        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || !in_array($role, self::USER_ROLES, true)) {
            $this->redirect('/settings/company', 'Controlla nome, email e ruolo del nuovo utente.', 'error');
        }

        $password = '';
        $userId = 0;
        try {
            $password = self::randomPassword();
            $passwordHash = self::passwordHash($password);
            $this->db->beginTransaction();
            $this->lockActiveOrganization($organizationId);
            $statement = $this->db->prepare(
                "INSERT INTO users (organization_id, name, email, password_hash, role, account_type, active)
                 VALUES (?, ?, ?, ?, ?, 'HUMAN', 1)"
            );
            $statement->execute([$organizationId, $name, $email, $passwordHash, $role]);
            // Con PDO MySQL lastInsertId deve essere letto prima del commit.
            $userId = (int) $this->db->lastInsertId();
            $this->assertStoredPassword($userId, $organizationId, $password);
            $this->db->commit();
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            $message = str_contains(strtolower($exception->getMessage()), 'duplicate')
                ? 'Esiste già un utente con questo indirizzo email.'
                : ($exception instanceof DomainException ? $exception->getMessage() : 'Non è stato possibile creare l’utente.');
            $this->redirect('/settings/company', $message, 'error');
        }

        $_SESSION['generated_credentials'] = ['name' => $name, 'email' => $email, 'password' => $password];
        $this->audit('CREATE_USER', 'user', $userId, ['email' => $email, 'role' => $role]);
        $this->redirect('/settings/company', 'Utente creato. Copia subito la password temporanea.');
    }

    public function editUser(string $id): never
    {
        $organizationId = $this->requireOrganizationAdministrator();
        $statement = $this->db->prepare(
            "SELECT id, name, email, role, active, last_login_at, created_at
             FROM users
             WHERE id = ? AND organization_id = ? AND role <> 'SUPERUSER'"
        );
        $statement->execute([(int) $id, $organizationId]);
        $user = $statement->fetch();
        if (!$user) {
            $this->redirect('/settings/company', 'Utente non trovato.', 'error');
        }

        $roles = self::USER_ROLES;
        $isCurrentUser = !Auth::isSuperuser() && (int) $user['id'] === Auth::id();
        $this->view->render('settings/user-edit', compact('user', 'roles', 'isCurrentUser') + [
            'title' => 'Modifica utente',
        ]);
    }

    public function updateUser(string $id): never
    {
        $organizationId = $this->requireOrganizationAdministrator();
        $name = trim((string) ($_POST['name'] ?? ''));
        $email = mb_strtolower(trim((string) ($_POST['email'] ?? '')));
        $role = (string) ($_POST['role'] ?? '');
        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || !in_array($role, self::USER_ROLES, true)) {
            $this->redirect('/settings/users/' . (int) $id . '/edit', 'Controlla nome, email e ruolo dell’utente.', 'error');
        }

        $user = null;
        try {
            $this->db->beginTransaction();
            $this->lockActiveOrganization($organizationId);
            $statement = $this->db->prepare(
                "SELECT id, name, email, role, active
                 FROM users
                 WHERE id = ? AND organization_id = ? AND role <> 'SUPERUSER'
                 FOR UPDATE"
            );
            $statement->execute([(int) $id, $organizationId]);
            $user = $statement->fetch();
            if (!$user) {
                throw new DomainException('Utente non trovato.');
            }
            if (!Auth::isSuperuser() && (int) $user['id'] === Auth::id() && $role !== (string) $user['role']) {
                throw new DomainException('Per modificare il tuo ruolo deve intervenire un altro Titolare o Amministratore.');
            }

            $this->assertOwnerContinuity(
                $organizationId,
                (int) $user['id'],
                (string) $user['role'],
                (bool) $user['active'],
                $role,
                (bool) $user['active'],
            );
            $this->db->prepare(
                'UPDATE users SET name = ?, email = ?, role = ?, updated_at = NOW()
                 WHERE id = ? AND organization_id = ?'
            )->execute([$name, $email, $role, (int) $user['id'], $organizationId]);
            $this->db->commit();
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            $message = str_contains(strtolower($exception->getMessage()), 'duplicate')
                ? 'Esiste già un utente con questo indirizzo email.'
                : ($exception instanceof DomainException ? $exception->getMessage() : 'Non è stato possibile aggiornare l’utente.');
            $this->redirect('/settings/users/' . (int) $id . '/edit', $message, 'error');
        }

        $this->audit('UPDATE_USER', 'user', (int) $id, [
            'before' => ['name' => $user['name'], 'email' => $user['email'], 'role' => $user['role']],
            'after' => ['name' => $name, 'email' => $email, 'role' => $role],
        ]);
        $this->redirect('/settings/company', 'Utente e ruolo aggiornati.');
    }

    public function toggleUser(string $id): never
    {
        $organizationId = $this->requireOrganizationAdministrator();
        try {
            $this->db->beginTransaction();
            $this->lockActiveOrganization($organizationId);
            $statement = $this->db->prepare("SELECT id, role, active FROM users WHERE id = ? AND organization_id = ? AND role <> 'SUPERUSER' FOR UPDATE");
            $statement->execute([(int) $id, $organizationId]);
            $user = $statement->fetch();
            if (!$user) {
                throw new DomainException('Utente non trovato.');
            }
            $active = (bool) $user['active'];
            $newActive = !$active;
            if (!Auth::isSuperuser() && (int) $user['id'] === Auth::id() && !$newActive) {
                throw new DomainException('Non puoi disattivare il tuo stesso account.');
            }
            $this->assertOwnerContinuity(
                $organizationId,
                (int) $user['id'],
                (string) $user['role'],
                $active,
                (string) $user['role'],
                $newActive,
            );
            $this->db->prepare('UPDATE users SET active = ?, updated_at = NOW() WHERE id = ? AND organization_id = ?')
                ->execute([$newActive ? 1 : 0, (int) $id, $organizationId]);
            $this->db->commit();
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            $message = $exception instanceof DomainException ? $exception->getMessage() : 'Non è stato possibile aggiornare lo stato dell’utente.';
            $this->redirect('/settings/company', $message, 'error');
        }
        $this->audit('TOGGLE_USER', 'user', (int) $id, ['active' => $newActive]);
        $this->redirect('/settings/company', 'Stato dell’utente aggiornato.');
    }

    public function resetUserPassword(string $id): never
    {
        $organizationId = $this->requireOrganizationAdministrator();
        $statement = $this->db->prepare(
            "SELECT id, name, email FROM users
             WHERE id = ? AND organization_id = ? AND role <> 'SUPERUSER'"
        );
        $statement->execute([(int) $id, $organizationId]);
        $user = $statement->fetch();
        if (!$user) {
            $this->redirect('/settings/company', 'Utente non trovato.', 'error');
        }

        $password = self::randomPassword();
        try {
            $this->db->beginTransaction();
            $this->db->prepare('UPDATE users SET password_hash = ?, updated_at = NOW() WHERE id = ?')
                ->execute([self::passwordHash($password), (int) $user['id']]);
            $this->assertStoredPassword((int) $user['id'], $organizationId, $password);
            $this->db->commit();
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            $this->redirect('/settings/company', 'Non è stato possibile generare credenziali verificabili. Riprova.', 'error');
        }
        $_SESSION['generated_credentials'] = [
            'name' => (string) $user['name'],
            'email' => (string) $user['email'],
            'password' => $password,
        ];
        $this->audit('RESET_USER_PASSWORD', 'user', (int) $user['id']);
        $this->redirect('/settings/company', 'Nuova password generata. Copiala subito.');
    }

    public function changePassword(): never
    {
        $this->requireSuperuser();
        $current = (string) ($_POST['current_password'] ?? '');
        $password = (string) ($_POST['password'] ?? '');
        $confirmation = (string) ($_POST['password_confirmation'] ?? '');
        $statement = $this->db->prepare('SELECT password_hash FROM users WHERE id = ?');
        $statement->execute([Auth::id()]);
        $hash = (string) $statement->fetchColumn();
        if (!password_verify($current, $hash) || strlen($password) < 14 || $password !== $confirmation) {
            $this->redirect('/settings/company', 'Password attuale errata oppure nuova password non valida (minimo 14 caratteri).', 'error');
        }

        $this->db->prepare('UPDATE users SET password_hash = ?, updated_at = NOW() WHERE id = ?')
            ->execute([password_hash($password, PASSWORD_ARGON2ID), Auth::id()]);
        $this->audit('CHANGE_PASSWORD', 'user', Auth::id());
        $this->redirect('/settings/company', 'Password del superuser aggiornata.');
    }

    private function organizations(): array
    {
        $statement = $this->db->prepare(
            'SELECT id, business_name, vat_number, city, active
             FROM organizations WHERE id <> ? ORDER BY active DESC, business_name'
        );
        $statement->execute([Auth::homeOrganizationId()]);
        return $statement->fetchAll();
    }

    private static function randomPassword(): string
    {
        // Evita caratteri facilmente confondibili durante una consegna telefonica o manuale.
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789-_';
        $password = '';
        $last = strlen($alphabet) - 1;
        for ($index = 0; $index < 24; $index++) {
            $password .= $alphabet[random_int(0, $last)];
        }
        return $password;
    }

    private static function passwordHash(string $password): string
    {
        $hash = password_hash($password, PASSWORD_ARGON2ID);
        if (!is_string($hash) || $hash === '' || !password_verify($password, $hash)) {
            throw new DomainException('Il server non è riuscito a generare un hash password verificabile.');
        }
        return $hash;
    }

    private function assertStoredPassword(int $userId, int $organizationId, string $password): void
    {
        if ($userId <= 0) {
            throw new DomainException('Identificativo del nuovo utente non disponibile.');
        }
        $statement = $this->db->prepare(
            'SELECT password_hash FROM users WHERE id = ? AND organization_id = ? AND active = 1 FOR UPDATE'
        );
        $statement->execute([$userId, $organizationId]);
        $storedHash = $statement->fetchColumn();
        if (!is_string($storedHash) || !password_verify($password, $storedHash)) {
            throw new DomainException('Verifica delle credenziali salvate non riuscita.');
        }
    }

    private function lockActiveOrganization(int $organizationId): void
    {
        // Serialize account changes before locking users, without counting seats.
        $statement = $this->db->prepare('SELECT id FROM organizations WHERE id = ? AND active = 1 FOR UPDATE');
        $statement->execute([$organizationId]);
        if ($statement->fetchColumn() === false) {
            throw new DomainException('Azienda non disponibile.');
        }
    }

    private function assertOwnerContinuity(
        int $organizationId,
        int $userId,
        string $currentRole,
        bool $currentActive,
        string $newRole,
        bool $newActive,
    ): void {
        if ($currentRole !== 'OWNER' || !$currentActive || ($newRole === 'OWNER' && $newActive)) {
            return;
        }

        $statement = $this->db->prepare(
            "SELECT id FROM users
             WHERE organization_id = ? AND role = 'OWNER' AND active = 1
             ORDER BY id FOR UPDATE"
        );
        $statement->execute([$organizationId]);
        $activeOwnerIds = array_map('intval', $statement->fetchAll(\PDO::FETCH_COLUMN));
        if (count(array_diff($activeOwnerIds, [$userId])) === 0) {
            throw new DomainException('L’azienda deve mantenere almeno un Titolare attivo.');
        }
    }
}
