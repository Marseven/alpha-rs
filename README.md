# Relief Services (alpha-rs)

Application Laravel d'assurance / assistance / évacuation sanitaire pour le
marché gabonais : site public, demande de devis avec pièces justificatives,
espace client, back-office d'administration, simulateur, annuaire d'hôpitaux et
paiement en ligne Airtel Money / Moov Money via **PVit** (agrégateur unique).

> 🚀 **Nouveau·elle sur le projet ?** Commencez par le
> [**Guide de prise en main**](docs/ONBOARDING.md).

- **Framework :** Laravel 12 (PHP 8.2+). Migration 8→12 réalisée par paliers,
  voir [`docs/UPGRADE_EXECUTION_PLAN.md`](docs/UPGRADE_EXECUTION_PLAN.md).
- **Front :** Blade (couche de vue), Livewire 3, Alpine.js, Tailwind 3,
  build **Vite** (`public/build/` committé).
- **Auth :** Jetstream 5 / Fortify / Sanctum 4.
- **Tests :** PHPUnit 11 (SQLite en mémoire) ; `vendor/` **committé** pour le
  déploiement git-pull.

## Installation

```bash
git clone https://github.com/Marseven/alpha-rs.git
cd alpha-rs

composer install
cp .env.example .env
php artisan key:generate

# Configurer la base de données et les passerelles de paiement dans .env
php artisan migrate

pnpm install
pnpm build         # ou: pnpm dev (serveur de dev Vite)
php artisan serve
```

> Sous MAMP, utiliser un binaire PHP 8.2 (`/Applications/MAMP/bin/php/php8.2.x/bin/php`).

## Variables d'environnement

Outre les variables Laravel standard (`APP_*`, `DB_*`, `MAIL_*`), configurer :

| Variable | Rôle |
|---|---|
| `PVIT_BASE_URL` | API PVit (défaut `https://api.mypvit.pro`) |
| `PVIT_ACCOUNT_CODE_AIRTEL` / `PVIT_ACCOUNT_CODE_MOOV` | Comptes d'opération PVit (`ACC_…`) qui encaissent en live, un par opérateur ; un opérateur sans compte n'est pas proposé |
| `PVIT_ACCOUNT_CODE` | Compte TEST, utilisé pour les deux opérateurs tant que `PVIT_LAB=true` |
| `PVIT_SECRET_PASSWORD` | Mot de passe de l'API Renew Secret (la clé `X-Secret` dure 1 h, renouvelée automatiquement) |
| `PVIT_URL_CODE_SECRET` / `PVIT_URL_CODE_LINK` / `PVIT_URL_CODE_STATUS` | Codes URL des API PVit |
| `PVIT_URL_CODE_PAYMENT` / `PVIT_URL_CODE_KYC` | Facultatifs : codes des API REST et KYC, pour `php artisan pvit:sandbox-payment` seulement (validation sandbox) |
| `PVIT_CALLBACK_URL_CODE` | Code (12 car. max) de l'URL de webhook déclarée chez PVit |
| `PVIT_SUCCESS_URL_CODE` / `PVIT_FAILURE_URL_CODE` | Facultatifs : codes des URL de retour, envoyés seulement s'ils sont renseignés |
| `PVIT_LAB` | `true` tant que le compte de lab PVit est branché : seuls les administrateurs peuvent payer (défaut `false`) |
| `PVIT_CHECKOUT_BASE_URL` | Facultatif : page de paiement PVit qui ouvre une clé renvoyée par l'API lien (défaut `https://checkout.mypvit.pro`) |
| `PVIT_WEBHOOK_TOKEN` | Jeton aléatoire de l'URL du webhook (`/notify/pvit/{jeton}`) |
| `PVIT_OWNER_CHARGE` | Qui paie les frais PVit : `CUSTOMER` (décidé) ou `MERCHANT` |

Le client est redirigé vers la page de paiement PVit. Le webhook `/notify/pvit/{jeton}`
n'est jamais cru sur parole : chaque notification est confirmée par l'API Statut de
PVit, et `payments:reconcile` (cron, toutes les 5 min) rattrape les webhooks perdus.
Détails : [`docs/modules/pvit.md`](docs/modules/pvit.md). Singpay est inactif (code
conservé, non branché) ; E-Billing a été retiré.

Toutes ces clés sont **obligatoires en production** et ne doivent jamais être
commitées. Voir [`SECURITY.md`](SECURITY.md) pour la rotation des secrets.

## Tests

La suite tourne sur SQLite en mémoire (configuré dans `phpunit.xml`).

```bash
php artisan test                       # toute la suite
php artisan test tests/Feature/Security # tests de sécurité / non-régression
```

Les tests de `tests/Feature/Security` couvrent : IDOR sur devis/dossiers,
changement de mot de passe, accès back-office + RBAC, signature et montant des
webhooks de paiement, validation des uploads. Ils servent de filet
anti-régression, notamment pendant la migration Laravel 12.

> La suite est verte (~139 tests, 6 skippés). Historique de la migration :
> [`docs/MIGRATION-L12.md`](docs/MIGRATION-L12.md).

## Sécurité

Voir [`SECURITY.md`](SECURITY.md) : rotation des secrets, webhooks signés +
inquiry serveur-à-serveur, contrôle d'accès (Policies + RBAC), **stockage privé
des documents** et téléchargement contrôlé (`/files/quotes|folders/{id}/{field}`).

Migration des documents existants vers le stockage privé :

```bash
php artisan sensitive-files:migrate          # copie (non destructif)
php artisan sensitive-files:migrate --delete # supprime les originaux publics
```

Détails de durcissement : [`docs/HARDENING_REPORT.md`](docs/HARDENING_REPORT.md).
Déploiement et bascule `vendor/` : [`docs/DEPLOYMENT.md`](docs/DEPLOYMENT.md).

## Déploiement

Déploiement **git-pull, sans Docker** : `vendor/` **et** `public/build/` sont
committés, la prod ne lance donc ni `composer install` ni `npm build`.

```bash
bash deploy.sh
```

Le script fait : `git reset --hard origin/main` → `composer dump-autoload -o`
(best-effort) → **baseline** des migrations legacy → `migrate --force` →
`optimize:clear` + `config:cache` + `view:cache`.

⚠️ **Pas de `route:cache`** (routes en closure non sérialisables). `.env` de
prod : `APP_DEBUG=false` + secrets renseignés. Vérifier que
`public/upload/.htaccess` est déployé (blocage d'exécution). Détails :
[`docs/DEPLOYMENT.md`](docs/DEPLOYMENT.md) · [`docs/ONBOARDING.md`](docs/ONBOARDING.md).

> Après une modif front, committer `public/build/` (regénéré par `pnpm build`).

## CI

Le workflow [`.github/workflows/tests.yml`](.github/workflows/tests.yml) installe
PHP 8.2, les dépendances Composer, génère une clé et exécute `php artisan test`
sur SQLite à chaque push / pull request.
