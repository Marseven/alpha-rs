# Sécurité — Relief Services (alpha-rs)

## Secrets et rotation

Aucun secret ne doit figurer dans le code ou être commité. Tous les secrets
vivent dans `.env` (voir `.env.example` pour la liste).

> ⚠️ **Secrets historiquement compromis.** Des identifiants Singpay étaient
> codés en dur dans `PaymentController` et des dumps SQL étaient exposés dans
> `public/upload/quote/`. Ces valeurs sont **présentes dans l'historique Git**
> et doivent être considérées comme **compromises**.

### Procédure de rotation (à exécuter)

1. **Singpay** (inactif depuis le passage à PVit) : révoquer `client_id` /
   `client_secret` côté tableau de bord Singpay et vérifier le wallet et le
   compte de disbursement. Retirer les `SINGPAY_*` du `.env` de production.
2. **E-Billing (CGI)** (retiré) : révoquer `username` / `shared_key` et retirer
   les `EBILLING_*` ainsi que les anciens alias `SERVER_URL`, `POST_URL`,
   `USER_NAME`, `SHARED_KEY` du `.env` de production.
3. **PVit** : choisir un `PVIT_SECRET_PASSWORD` fort dans l'espace marchand et
   générer un `PVIT_WEBHOOK_TOKEN` aléatoire (32 octets, par exemple
   `php -r 'echo bin2hex(random_bytes(32));'`). Retirer `PAYMENT_WEBHOOK_SECRET`
   et `PAYMENT_REQUIRE_PROVIDER_INQUIRY`, devenus inutiles.
4. **Purge de l'historique Git** : les dumps SQL et secrets restent récupérables
   via l'historique. Purger avec `git filter-repo` (ou BFG) puis forcer la
   réécriture côté remote, après coordination avec l'équipe :
   ```bash
   git filter-repo --path public/upload/quote/satelisplus_1643361684_shap.sql --invert-paths
   git filter-repo --path public/upload/quote/satelisplus_1643361814_shap.sql --invert-paths
   # + nettoyer PaymentController dans l'historique si nécessaire
   ```
5. **Données tierces** : les dumps exposés appartenaient à un autre système
   (« satelisplus », gestion de décodeurs) — prévenir ce tiers : ses comptes
   marchands / tokens sont potentiellement compromis.

## Webhooks de paiement

PVit est l'agrégateur unique ; ses notifications **ne sont pas signées**. Le
modèle de confiance est donc le suivant :

- `POST /notify/pvit/{jeton}` : le jeton aléatoire (`PVIT_WEBHOOK_TOKEN`) est
  comparé en temps constant ; un jeton faux ou absent répond 404 sans aucun appel
  sortant ; un contenu mal formé répond 400. Route limitée à 60 requêtes/min,
  hors CSRF.
- Une notification valide reçoit **toujours** un 200 qui renvoie le
  `transactionId` et le `code` reçus, comme l'exige PVit, quelle que soit
  l'issue (payé, refusé, non confirmé, PVit injoignable, montant faux, référence
  inconnue…). L'issue ne va qu'au journal ; un paiement non confirmé reste en
  attente pour `payments:reconcile`.
- Chaque appel portant le bon jeton est journalisé à l'entrée puis avec le code
  HTTP renvoyé (référence, `transactionId`, statut, code, Content-Type), jamais le
  jeton de l'URL, le numéro du payeur (`customerID`) ni le corps brut. Sans le
  bon jeton : une seule ligne, sans aucun champ fourni par l'appelant, au plus 5
  par minute et par IP, pour que le journal ne puisse pas être inondé. Une
  erreur réseau vers PVit est journalisée sans son URL (codes de compte et d'URL).
- Le contenu de la notification ne sert qu'à savoir **quel** paiement vérifier.
  Statut, référence et montant viennent toujours de l'**API Statut de PVit**
  (serveur à serveur, `X-Secret`), en *fail-closed* : sans confirmation, le
  paiement reste en attente.
- Le montant attendu est calculé côté serveur (`PaymentAmountResolver`). Seules
  les transitions `PENDING → PAID` et `PENDING → REFUSED` sont permises, sous
  verrou de ligne, idempotentes sur rejeu (`PaymentSettlementService`).
- La page de retour `/paiement/retour` ne croit **jamais l'URL** (`?issue=` est
  ignoré) : elle n'affiche que les paiements du client connecté (correctif C3 de
  l'audit du 2026-12-15). Un paiement encore en attente y est confirmé
  serveur à serveur par l'API Statut, via `PaymentSettlementService` (mêmes
  règles que le webhook : montant, idempotence, état) ; limitée à 20 visites
  par minute et par client, et à une interrogation de PVit par paiement toutes
  les 15 s ; le rechargement automatique s'arrête après 10 min.
- La réponse de l'API lien n'ouvre que trois destinations : une URL `https://`
  valide sans identifiants avant l'hôte, une clé `[A-Za-z0-9_-]{1,64}` ouverte sur `PVIT_CHECKOUT_BASE_URL`, ou,
  si PVit renvoie l'un de nos codes de redirection (transaction déjà simulée en
  mode lab), notre propre page `/paiement/retour`. Elle doit porter le statut
  `SUCCESS` et, si elle en renvoie une, notre référence ; sinon le paiement
  n'est pas lancé et aucun paiement en attente n'est créé.
- `PVIT_LAB=true` (compte de lab PVit branché) : seuls les administrateurs
  peuvent lancer un paiement, car une transaction simulée « Succès » créditerait
  sinon un vrai devis sans encaissement. Les autres sont refusés avant tout
  appel à PVit, sans ligne de paiement créée.
- `php artisan pvit:sandbox-payment` (validation sandbox PVit) refuse de tourner
  sans `PVIT_LAB=true` (drapeau local : d'où le plafond de 5 000 XAF et la
  confirmation exigée avant chaque débit), valide montant, numéro et opérateur,
  et crée un paiement rattaché à aucun devis ni dossier ni client. Le numéro est masqué dans les
  journaux (`074***111`) ; ni le nom renvoyé par l'API KYC ni aucun corps de
  réponse PVit n'y figurent ; la console les affiche. À retirer une fois la
  checklist PVit validée.
- `payments:reconcile` (cron, toutes les 5 min) revérifie les paiements en
  attente auprès de PVit. Il expire ceux que PVit ne confirme pas après 24 h ;
  si PVit est injoignable, il attend 7 jours. Un paiement expiré que PVit
  confirme ensuite est tout de même crédité.
- Un devis ou dossier déjà payé ou traité n'est jamais refacturé ni ramené à
  « payé » ; l'initiation est verrouillée par dossier contre le double clic.
- La clé `X-Secret` (valable 1 h) est mise en cache **chiffrée** et n'apparaît
  jamais dans les logs ; le mot de passe de rotation est envoyé dans le corps de
  la requête, jamais dans l'URL.

Singpay est **inactif** (code conservé, aucune route, liaison ni appel) et
E-Billing a été **retiré**.

## Contrôle d'accès

- Ressources client (devis, dossiers, paiements) protégées par des **Policies**
  (`QuotePolicy`, `FolderPolicy`) : un client n'accède qu'à ses propres données.
- Back-office protégé par le middleware `admin` (`IsAdmin`) + permissions fines
  `he_can()` (qui interrompt désormais réellement la requête via `abort(403)`).
- Changement de mot de passe réservé à l'utilisateur authentifié avec
  vérification de l'ancien mot de passe.

## Uploads

Les documents uploadés sont restreints (extensions `pdf/jpg/jpeg/png`, MIME réel
vérifié, 10 Mo max) et stockés sous un nom généré côté serveur, **sur le disque
privé** `storage/app/private/*` (plus jamais sous `public/`). Ils ne sont
servis que via des routes authentifiées et contrôlées par Policy :
`GET /files/quotes/{quote}/{field}` et `GET /files/folders/{folder}/{field}`
(champs whitelistés, chemin lu sur le modèle, jamais sur la requête).
Un `.htaccess` dans `public/upload` reste en défense en profondeur pour les
fichiers legacy non encore migrés.

**Migration des fichiers existants :** `php artisan sensitive-files:migrate`
(puis `--delete` après vérification) déplace les anciens fichiers publics vers
le stockage privé.

## Signaler une vulnérabilité

Contacter l'équipe technique en privé. Ne pas ouvrir d'issue publique.
