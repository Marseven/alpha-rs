# Module paiement-carte — Visa / Mastercard par PVit        statut : livré, à activer · 2026-12-23 (OK Richard, interface A)

**Conclusion** : la carte devient un troisième moyen de paiement du parcours actuel (service `VISA_MASTERCARD` de l'API lien, compte PVit dédié). Aucune donnée de carte ne passe chez nous, aucune migration. Elle reste invisible tant que `PVIT_ACCOUNT_CODE_CARD` est vide, et `PVIT_CARD_ACCESS=admin` la réserve aux administrateurs pour l'essai réel.

**But** : encaisser un devis par carte. **Acteurs** : client propriétaire (Policy `pay`), PVit (serveur à serveur), admin (rapatriement et remboursement hors de l'application).

**Scénario nominal** : 1. le client choisit « Carte bancaire » et clique « Payer » → 2. montant calculé serveur, lien demandé avec le compte carte et le téléphone du devis → 3. saisie de la carte sur la page PVit → 4. retour sur `/paiement/retour`, webhook, confirmation par l'API Statut → 5. paiement et devis PAID, mails habituels.
**Erreurs** : compte carte absent → option non proposée et refusée côté serveur · téléphone inutilisable → message clair, rien n'est créé · carte refusée → REFUSED, le client peut recommencer · PVit injoignable → comportement actuel.

## Règles
- RM-1 Un compte par moyen de paiement, jamais de repli d'un compte sur un autre (règle existante).
- RM-2 `customer_account_number`, obligatoire pour la carte, vient du téléphone du devis ou du dossier, chiffres seuls, `241` ramené à `0`. En ligne : 45 numéros gabonais sur 46, 1 trop court. Pas de champ en plus.
- RM-3 Un paiement REFUSED redevient PAID si l'API Statut confirme SUCCESS. On la redemande à chaque notification, sur la page de retour, avant d'ouvrir un nouveau lien (refus de moins de 24 h) et par `payments:reconcile` (moins de 24 h, une fois par 30 min). Après 7 jours, ou sans opérateur connu, le refus est définitif. Avant ce module il restait refusé : un client dont la 1re tentative échoue et la 2e passe sur la même page serait débité sans que son devis soit payé.
- RM-4 Montant confirmé ≠ montant attendu → jamais crédité (règle existante).

## Code (branche `feat/pvit-card-payment`, depuis `main`)
| Lot | Contenu |
| --- | --- |
| A, sans effet visible | `MobileOperator` renommé `PaymentMethod` (13 fichiers de `app/`) ; champ `operator` et colonne inchangés |
| B | cas `Card = 'VISA_MASTERCARD'`, `accounts.VISA_MASTERCARD`, service et téléphone dans `createPaymentLink`, RM-3, commande sandbox limitée à Airtel et Moov |
| C | page du devis, `docs/DEPLOYMENT.md`, contrôle facultatif dans `deploy.sh` |

**Interface** (`quote/pay.blade.php`), titre « Votre moyen de paiement » :
- **A, recommandée** : trois tuiles identiques, « Airtel Money », « Moov Money », « Carte bancaire » (sous-titre « Visa, Mastercard »). Style actuel, une ligne sur ordinateur, empilées sur téléphone.
- **B** : deux groupes titrés, « Mobile money » et « Carte bancaire ». Plus clair s'il y a un jour plus de 4 moyens, plus long sur téléphone.
- **C** : mobile money en avant, carte derrière un lien « Payer autrement ». Favorise le mobile money, mais cache la carte aux clients de l'étranger.

**Sécurité** : carte saisie chez PVit uniquement · le téléphone est désormais transmis à PVit, pour la carte seulement, jamais journalisé (erreurs déjà masquées) · la page carte peut s'ouvrir chez une banque : hôte à relever au premier lien avant toute liste blanche · `security-reviewer` une fois, avant la PR.

**Tests (avant le code)** : bon compte, bon service et téléphone normalisé · carte absente si non configurée · téléphone inutilisable · refus puis succès (RM-3) · REFUSED sans confirmation reste REFUSED · Airtel et Moov : requête inchangée · lien en attente non réutilisé d'un moyen à l'autre · commande sandbox refuse la carte. Contrôles de la CI en local, puis un seul push.

## Avant d'activer
**Richard** : compte d'opération « Visa ou Mastercard » dans PVit, `PVIT_ACCOUNT_CODE_CARD` et `PVIT_CARD_ACCESS=admin` dans le `.env`, `bash deploy.sh`, compte bancaire de rapatriement, un paiement réel, puis `PVIT_CARD_ACCESS=all`. Retour arrière : `PVIT_CARD_ACCESS=none` et `deploy.sh` (garder le compte, il confirme les paiements en cours).
**À demander à PVit** : 3-D Secure obligatoire ? · nombre d'essais par lien limité ? · comment une contestation (rétrofacturation) nous est-elle signalée ? · frais et plafonds · frais à la charge du client possibles pour la carte ? · carte de test ? · le lien reste-t-il ouvert après un refus ? · remboursement · le montant de l'API Statut est-il hors frais ?
**Conditions générales** : elles ne parlent ni de paiement ni de remboursement ; la politique de confidentialité ne cite pas l'envoi du téléphone à PVit. Texte à fournir par Richard avant l'activation.

## Livré
**Code** : `Enums/PaymentMethod` (ex-`MobileOperator`), `Pvit/PvitPhone`, `PvitClient`, `PvitGateway`, `PaymentSettlementService` et `CustomerPayments` (RM-3), `PaymentInitiation::errorMessage()`, pages du devis et de retour, `deploy.sh`. **Tests** : 438 verts, dont 47 nouveaux ; page vérifiée à la main sur ordinateur et téléphone.
**Revue sécurité** : 0 critique, 0 haute, 3 moyennes. Corrigés : filet complet de RM-3, `PVIT_CARD_ACCESS` séparé du compte, numéro masqué avant la coupe des erreurs, numéros faux refusés, carte absente en lab sans son compte. Restent ouverts : fraude et contestations (questions à PVit ; plafond de liens par client si besoin) · dossier refusé par l'administration puis payé, qui passe à « payé » (existant) · limite d'essais partagée entre la page de retour et « Payer », d'où un 429 possible (existant) · liste blanche de l'hôte de la page carte, au premier lien réel.
**Écarts** : `PVIT_CARD_ACCESS`, ajouté après la revue · fichier d'exemple des variables à compléter par Richard (accès refusé à Claude).
**Non vérifié** : aucun lien carte réel n'a été ouvert ; la forme de `url`, l'opérateur renvoyé par l'API Statut et le montant hors frais se vérifient au premier paiement.

**Hors module** : remboursement dans l'application, rapatriement, paiement en plusieurs fois, bouton de paiement des dossiers.
