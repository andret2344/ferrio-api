---
paths:
  - "config/packages/security.yaml"
  - "src/Entity/AdminUser.php"
  - "src/Repository/AdminUserRepository.php"
  - "src/Controller/Admin/SecurityController.php"
  - "src/Controller/WebController.php"
  - "src/Command/CreateAdminUserCommand.php"
  - "src/Command/ChangeAdminUserPasswordCommand.php"
  - "src/Command/PasswordGenerator.php"
  - "templates/index.html.twig"
  - "templates/components/topbar.html.twig"
  - "migrations/Version20260721120000.php"
  - "tests/Controller/Admin/SecurityControllerTest.php"
  - "tests/Fixture/AdminUserFixture.php"
  - "tests/Command/ChangeAdminUserPasswordCommandTest.php"
---

## Admin authentication

Form login + server session, no JWT: the admin is server-rendered Twig navigated by the browser, so a `Bearer`
header could not protect page navigations without an SPA rewrite. `remember_me` is on with `always_remember_me`
and a 30-day lifetime.

The **app root `/` is the login page** - it is both `login_path` and `check_path`, so the firewall intercepts the
POST and `WebController::index` only ever renders the GET (or redirects an already-authenticated user to
`admin_index`). There is no `/admin/login`. Logout is `/admin/logout` (`SecurityController::logout`, an empty body
intercepted by the firewall, CSRF-protected).

Admins live in the `admin_user` table (entity `AdminUser`), which is entirely separate from the Firebase end-users -
those still have no DB table at all. `AdminUserRepository` implements the Doctrine bridge's `UserLoaderInterface`
(note the namespace: `Symfony\Bridge\Doctrine\Security\User\UserLoaderInterface`, **not** security-core) and matches
`email OR username`, which is what lets a single login field accept either. The provider therefore carries no
`property` key. Passwords use the `auto` hasher; `when@test` pins the cheapest legal work factor so hashing never
slows the suite.

The login form posts **`username`** and **`password`**, not Symfony's default `_username` / `_password`
(`username_parameter` / `password_parameter` in security.yaml). Password managers match fields by name, and the
leading underscore defeats some of their heuristics; the field `id`s, the `autocomplete` tokens
(`username` / `current-password`) and `form[action]` are part of that same contract and are asserted by
`SecurityControllerTest::testLoginFormExposesPasswordManagerFriendlyFields`. Never put `autocomplete='off'`
on this form.

Provisioning is CLI-only - there is no in-panel admin management UI and no self-service password reset (no
`symfony/mailer`). Both commands mint passwords through the shared `PasswordGenerator`:

```bash
php bin/console app:user:create      # interactive: e-mail, username, hidden password (empty -> generated and printed)
php bin/console app:user:password    # changes an existing account's password; takes e-mail or username
```

Changing a password does **not** revoke existing sessions - they are server-side and not derived from the hash.

The first admin is seeded by `Version20260721120000` from the retired `HTTP_BASIC_AUTH_USERNAME` /
`HTTP_BASIC_AUTH_PASSWORD` env vars (e-mail placeholder `admin@null.com`); it skips the insert when they are unset.
The migration has run everywhere and the env vars are gone - the Docker `secrets.env` never carried them -
so the migration stays only as history; do not reintroduce them.

The topbar renders a Gravatar identicon (keyed by a SHA-256 of the lowercased e-mail, mirroring `FirebaseUserLookup`'s
avatar rule) opening a dropdown with the username, e-mail and Logout - only when `app.user` is set.

Admin controller tests authenticate with `$this->client->loginUser($admin)` (an `AdminUserFixture` row; the hash is
never verified, so no hashing cost) rather than `PHP_AUTH_*` headers. An unauthenticated `/admin/*` request is a
**302 to `/`**, not a 401 - there is no Basic Auth challenge any more. Tests that assert this call
`$this->client->getCookieJar()->clear()` first to shed the session `loginUser` set.
