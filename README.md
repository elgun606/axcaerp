# AXCA ERP (təmiz yenidən qurulma)

- Hosting: Namecheap (cPanel). `main`-ə push → GitHub Actions → SSH/rsync ilə `DEPLOY_PATH`.
- Serverdə `config.local.php` yaradılır (nümunə: `config.local.example.php`), GitHub-a getmir.
- Köhnə sistem: `elgun606/axca` (modullar oradan seçilib köçürülür).

Modullar: giriş (login/logout/profil), dashboard (admin.php).
