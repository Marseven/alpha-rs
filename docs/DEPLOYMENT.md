# Déploiement — Hostinger (sans Docker, sans Composer/npm serveur)

Modèle de déploiement **réel et validé en production** pour ce projet.

- Déploiement = **`git pull` seul**. `vendor/` **et** `public/build/` sont
  **versionnés** dans le dépôt → aucun `composer install` ni `npm` sur l'hôte.
- L'application est **Laravel 12** → elle **exige PHP 8.2** côté web.

## ⚠️ Point n°1 — PHP 8.2 pour le SITE WEB (pas seulement le CLI)

Sur cet hébergement (CloudLinux/LiteSpeed), le **PHP par défaut en SSH/CLI est
8.0**, mais le PHP qui sert le site se règle **séparément** dans hPanel.

1. hPanel → **Sites web** → `reliefservices.net` → **Avancé → Configuration PHP**.
2. **Version PHP → 8.2** (ou 8.3) → Enregistrer.
3. **Extensions** : `sodium`, `intl`, `gd`, `bcmath`, `mbstring`, `curl`, `zip`,
   `exif`, `fileinfo`, `openssl`, `tokenizer`, `dom`, `pdo_mysql`.

> Symptôme si le web est resté en 8.0 : HTTP 500 partout (y compris `/up`) avec,
> dans la sortie, « *Your Composer dependencies require a PHP version >= 8.2.0* »
> (émis par `vendor/composer/platform_check.php`). ⇒ le domaine n'est pas en 8.2.

Pour lancer artisan en CLI, **forcer le binaire 8.2** (le `php` par défaut = 8.0) :
```bash
/opt/alt/php82/usr/bin/php artisan <commande>
```

## Déploiement standard (à chaque mise à jour)

```bash
cd ~/domains/reliefservices.net/public_html
git pull origin main
rm -f bootstrap/cache/*.php        # purge un éventuel cache config/route hérité
```
C'est tout : `vendor/` et `public/build/` arrivent par le pull. Recharger le site.

Vérifier : `https://reliefservices.net/up` doit renvoyer
`{"status":"ok","database":"ok"}`.

## Base de données & migrations (⚠️ table `migrations` désynchronisée)

La base de prod contient déjà toutes les tables **mais la table `migrations`
n'est pas synchronisée** : un `php artisan migrate` « nu » échoue avec
`SQLSTATE[42S01] ... Table 'simulators' already exists` (il tente de recréer des
tables existantes).

**L'application est conçue pour tourner SANS migration en attente** :
- `SoftDeletes` est **désactivé** sur `Quote/Folder/Payment` (la colonne
  `deleted_at` n'existe pas en prod) ;
- `profile_photo_path` absent = photo par défaut (aucune erreur) ;
- les index additionnels = perf uniquement.

Donc **ne pas lancer `migrate`** en routine. Si un jour il faut appliquer de
nouvelles migrations :
1. Synchroniser d'abord la table `migrations` (marquer comme exécutées les
   migrations dont les tables existent déjà) — insérer leurs noms dans
   `migrations`, ou repartir d'un `schema:dump` aligné.
2. Puis exécuter uniquement les migrations voulues avec le binaire 8.2 :
   `/opt/alt/php82/usr/bin/php artisan migrate --force`.
3. Pour ré-activer les soft deletes : remettre `use SoftDeletes` sur les 3
   modèles **après** avoir appliqué `add_soft_deletes` (colonne `deleted_at`).

## Document root

Le domaine sert `public_html/`, avec un `.htaccess` racine qui réécrit vers
`public/` (le vrai docroot Laravel). Une sonde de test doit donc être placée
dans `public/` (ex. `public/phpver.php`), pas à la racine — et **supprimée**
après usage (ne jamais laisser de `phpinfo`/version en ligne).

## Variables d'environnement (`.env` de prod, non versionné)

```env
APP_ENV=production
APP_DEBUG=false
APP_URL=https://reliefservices.net

DB_CONNECTION=mysql
DB_HOST=localhost
DB_DATABASE=u670117648_alpha
DB_USERNAME=...
DB_PASSWORD=...

SESSION_DRIVER=database

# Paiement PVit (cf. SECURITY.md et docs/modules/pvit.md)
PVIT_ACCOUNT_CODE_AIRTEL=ACC_... ; PVIT_ACCOUNT_CODE_MOOV=ACC_...   # live : un compte par opérateur
PVIT_ACCOUNT_CODE_CARD=      # facultatif : compte « Visa ou Mastercard » ; vide, la carte n'est pas proposée
PVIT_CARD_ACCESS=admin       # admin (essai réel), all (tous les clients, valeur par défaut) ou none (carte fermée)
PVIT_ACCOUNT_CODE=ACC_...    # compte TEST, utilisé seulement avec PVIT_LAB=true
PVIT_SECRET_PASSWORD=...
PVIT_URL_CODE_SECRET=... ; PVIT_URL_CODE_LINK=... ; PVIT_URL_CODE_STATUS=...
PVIT_URL_CODE_PAYMENT=... ; PVIT_URL_CODE_KYC=...   # facultatifs : commande de test sandbox seulement
PVIT_CALLBACK_URL_CODE=...   # 12 caractères max : le CODE de l'URL, pas l'URL
PVIT_SUCCESS_URL_CODE=      # facultatif (voir étape 3 ci-dessous)
PVIT_FAILURE_URL_CODE=      # facultatif
PVIT_CHECKOUT_BASE_URL=https://checkout.mypvit.pro   # facultatif (valeur par défaut)
PVIT_LAB=false              # true tant que le compte de lab PVit est branché : seuls les admins paient
PVIT_WEBHOOK_TOKEN=...      # 32 octets aléatoires
PVIT_OWNER_CHARGE=CUSTOMER
QUOTE_PAYMENT_AMOUNT=50000
```
`APP_DEBUG=false` impératif en production. Retirer les anciennes variables
`SINGPAY_*`, `EBILLING_*`, `SERVER_URL`, `POST_URL`, `USER_NAME`, `SHARED_KEY`,
`PAYMENT_WEBHOOK_SECRET` et `PAYMENT_REQUIRE_PROVIDER_INQUIRY`.

## Mise en service PVit (une fois, dans l'espace marchand mypvit.pro)

1. **Comptes** : en production, PVit rattache un compte d'opération à **un seul
   opérateur**. Créer un compte Airtel et un compte Moov, et mettre leurs codes
   (`ACC_…`) dans `PVIT_ACCOUNT_CODE_AIRTEL` et `PVIT_ACCOUNT_CODE_MOOV`. Le
   client choisit son opérateur sur la page du devis ; un opérateur sans compte
   n'est pas proposé. En sandbox (`PVIT_LAB=true`), seul le « Compte TEST »
   (`PVIT_ACCOUNT_CODE`) sert, pour les deux opérateurs : les codes live peuvent
   donc être renseignés à l'avance.
   **Carte bancaire** : créer un compte « Visa ou Mastercard » et mettre son code
   dans `PVIT_ACCOUNT_CODE_CARD`, **avec `PVIT_CARD_ACCESS=admin`**, puis relancer
   `deploy.sh`, qui annonce qui voit la carte. Faire un paiement réel depuis un
   compte administrateur ; s'il est confirmé, passer à `all`. ⚠️ Sans
   `PVIT_CARD_ACCESS`, la carte est ouverte à tous dès que le compte est
   renseigné. Retour arrière, même en urgence : `PVIT_CARD_ACCESS=none`, puis
   `deploy.sh`. **Ne pas vider `PVIT_ACCOUNT_CODE_CARD`** : c'est ce compte qui
   permet de confirmer les paiements par carte en cours. L'argent ne va
   que vers un compte bancaire CEMAC, sur demande dans l'espace PVit (jusqu'à 5
   jours ouvrés), et PVit ne permet pas de décaissement depuis ce compte : un
   remboursement se fait hors de l'application.
2. **APIs** : définir le mot de passe de l'API Renew Secret et relever les codes
   URL des API *renew-secret*, *link* et *status*, plus *rest* et *kyc* pour la
   validation en sandbox (ci-dessous).
3. **Urls** : déclarer l'URL de callback et relever son code (12 caractères max) :
   - Callback : `https://reliefservices.net/notify/pvit/<PVIT_WEBHOOK_TOKEN>`
   - Redirections : **facultatives chez nous**. La page `/paiement/retour` déduit
     l'issue du dernier paiement du client, confirmé par l'API Statut ; elle
     ignore tout paramètre de l'URL. Si l'espace marchand permet d'en créer une,
     déclarer `https://reliefservices.net/paiement/retour` et mettre **le même
     code** dans `PVIT_SUCCESS_URL_CODE` et `PVIT_FAILURE_URL_CODE`. Sinon, les
     laisser vides : les champs ne sont alors pas envoyés à PVit. ⚠️ La doc de
     l'API lien les marque « obligatoires » : vérifier au premier paiement que
     PVit accepte le lien sans eux. En mode lab, PVit simule la transaction et
     renvoie ce code dans `url` au lieu d'une page de paiement : le client est
     alors envoyé sur `/paiement/retour` (constaté le 2026-12-17).
4. **IP** : faire autoriser par PVit l'IP sortante du serveur Hostinger.
5. Pendant les tests en lab, `PVIT_LAB=true` : seuls les administrateurs peuvent
   lancer un paiement (une transaction simulée « Succès » créditerait sinon un
   vrai devis sans encaissement). Le repasser à `false`, ou le retirer, en même
   temps que les identifiants live, puis relancer `deploy.sh`. ⚠️ Ne pas
   revenir en lab tant que des paiements live sont en attente : ils seraient
   cherchés sur le compte TEST, puis expirés alors que le client a été débité.
6. Renseigner le `.env`, relancer `deploy.sh` (il vérifie que les clés PVit sont
   chargées), puis passer la validation sandbox ci-dessous.

## Validation sandbox PVit (avant la mise en production)

PVit exige, sur le compte de lab : au moins 2 paiements réussis (montant
< 1 000 XAF), au moins 2 échoués (> 1 000 XAF), le callback acquitté à chaque
fois, l'API KYC et l'API Statut qui répondent. Le support PVit (2026-12-18) :
en sandbox, le **lien de paiement ne crée aucune transaction** ; les tests
passent par l'**API REST**. Le parcours client en production reste sur le lien.

Prérequis dans le `.env` : `PVIT_LAB=true`, `PVIT_URL_CODE_PAYMENT` (API *rest*)
et `PVIT_URL_CODE_KYC` (API *kyc*), puis `bash deploy.sh`. La commande refuse de
tourner sans `PVIT_LAB=true`. ⚠️ Ce drapeau est local : si le compte PVit passe
en live alors qu'il vaut encore `true`, la commande débiterait réellement. D'où
le plafond de 5 000 XAF, la confirmation demandée avant chaque débit (une
exécution non interactive refuse) et le retrait prévu de la commande une fois
la checklist validée.

```
cd ~/domains/reliefservices.net/public_html
/opt/alt/php82/usr/bin/php artisan pvit:sandbox-payment 500 074111111
/opt/alt/php82/usr/bin/php artisan pvit:sandbox-payment 900 074111111
/opt/alt/php82/usr/bin/php artisan pvit:sandbox-payment 1500 074111111
/opt/alt/php82/usr/bin/php artisan pvit:sandbox-payment 2000 074111111
```

Remplacer `074111111` (numéro des exemples de la doc PVit) par le numéro de
test que fournit PVit. Option `--operator=` : seul `AIRTEL_MONEY` figure dans la
doc ; le code de Moov est à demander à PVit.

Chaque commande affiche le titulaire donné par l'API KYC, crée un paiement en
attente rattaché à **aucun devis ni dossier** (rien de réel n'est crédité),
demande confirmation, lance le paiement REST, puis attend au plus 2 min
(`--wait=`) le résultat :
webhook PVit, ou API Statut interrogée toutes les 10 s. Attendu : `PAYÉ` pour
500 et 900, `REFUSÉ` pour 1500 et 2000 ; dans l'espace lab, « Code reçu » = 200
pour chaque transaction. Si le résultat reste « en attente », chercher
`PVit webhook received` dans `storage/logs/laravel.log`. Les paiements de test
apparaissent dans la liste admin avec la description « Test sandbox PVit » ;
les 2 réussis (1 400 XAF) sont comptés dans le total encaissé de l'admin. Si
PVit ne répond pas au paiement REST (délai dépassé), le paiement reste en
attente et la commande attend son résultat : ne pas relancer avant.

## Tâches planifiées (obligatoire)

Le cron exécute `payments:reconcile` toutes les 5 minutes : sans lui, un
paiement dont le webhook PVit s'est perdu reste en attente. Le webhook acquitte
toujours PVit (200), même quand l'API Statut n'a rien confirmé : PVit ne
renvoie donc pas la notification, et seul ce cron revérifie le paiement. Cron Hostinger avec
le binaire 8.2 :
```
* * * * * cd ~/domains/reliefservices.net/public_html && /opt/alt/php82/usr/bin/php artisan schedule:run >> /dev/null 2>&1
```

## Sécurité (rappel)

- `public/upload/.htaccess` présent (blocage exécution + extensions sensibles).
- Secrets uniquement dans `.env`. **Rotation des secrets historiquement exposés
  + purge de l'historique Git** : voir [`SECURITY.md`](../SECURITY.md).
- Documents sensibles → route authentifiée ; migration : `sensitive-files:migrate`.

## Note sur `vendor/` versionné

`vendor/` est committé **volontairement** pour permettre le déploiement par
`git pull` sur un hôte sans Composer. Il inclut les dépendances de dev (inertes
avec `APP_DEBUG=false`). Si un accès Composer devient disponible, on pourra
repasser à un `vendor` `--no-dev` et re-`.gitignore`r le dossier.

## Checklist post-déploiement

- [ ] hPanel : domaine en **PHP 8.2** + extensions (dont `sodium`)
- [ ] `git pull` effectué, `bootstrap/cache/*.php` purgé
- [ ] `https://reliefservices.net/up` → `{"status":"ok","database":"ok"}`
- [ ] Accueil, connexion client et back-office OK
- [ ] Aucune sonde `phpver.php` laissée en ligne
- [ ] Webhook `/notify/pvit/<jeton>` joignable par PVit (HTTPS) ; un jeton faux répond 404
- [ ] `deploy.sh` affiche « PVit: cles chargees OK »
- [ ] Cron `schedule:run` actif (`payments:reconcile` toutes les 5 min)
