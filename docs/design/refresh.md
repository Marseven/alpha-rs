# Design refresh : direction B « Lisible + structure claire »

**Retenue par Richard le 2026-12-15.** Une évolution du Design System v1 (`docs/DESIGN_SYSTEM.md`), pas une refonte :
couleurs, polices, rayons et composants restent identiques. Directions écartées : A (accessibilité seule, sans
restructuration des listes) et C (titres allégés, accueil recomposé, trop proche d'une refonte).

## Ce qui change

| Zone | Avant | Après |
| --- | --- | --- |
| Texte courant | 14–15 px | 16 px (`text-base`) ; légendes, pastilles et en-têtes de tableau ≥ 13 px ; eyebrows 12 px |
| Champs de formulaire | 15 px (zoom iOS au focus) | 16 px, classes partagées `.field`, `.field-label`, `.field-error` |
| CTA rouge | 2 par écran (en-tête + page) | 1 par écran : le rouge est l'action principale de la page (hero, envoi de formulaire) ; « Demander un devis » de l'en-tête passe en bleu, masqué sur `/quote` |
| Nav publique | « Accueil » toujours actif | page active réelle + `aria-current="page"`, menu mobile `aria-expanded` |
| En-tête mobile | marque et CTA sur 2 lignes | une ligne : marque `nowrap`, CTA court « Devis » sous 640 px |
| Accueil | services 2 col. (1 orpheline), étapes #8FC2ED 1,89:1 | 3 col. si 3 services, carte recommandée en bleu ; étapes primary-600 5,7:1 |
| Devis | 3 cartes sans repère | sections numérotées 1·2·3 + sommaire d'ancres, bouton « Envoyer ma demande » |
| Espace client | titre en double, 2 CTA, tableau défilant sur mobile | titre dans la barre, CTA unique dans la barre, cartes sous 768 px, recherche/pagination au-delà de 10 lignes |
| Profil | libellé gras, valeur grise | libellé gris, valeur en encre |
| Back-office | 8 KPI au même poids, « 50 000 / XAF » sur 2 lignes | 4 KPI d'activité, puis une bande de 4 repères ; montant et unité sur une ligne |

## Wireframe clé (Mes devis, 375 px)

```
[≡] Mes devis                    [+]   ← CTA unique (« Nouvelle demande » dès 640 px)
Suivez vos demandes de devis…
┌ RSA-2026-0142          (Reçue) ┐
│ Aline Ndong                     │
│ Devis médical · 13/12/2026      │
│ Télécharger   Voir le devis →   │
└─────────────────────────────────┘
```

## États

Vides : conservés (icône + phrase + action bleue). Erreurs : `@error` sous chaque champ, 14 px accent-700 (6,3:1).
Chargement : sans objet (pages serveur). Succès : `x-ui.alert` existant.

## Critères d'acceptation visuels

- Aucun texte courant sous 16 px ; aucun champ sous 16 px ; contraste ≥ 4,5:1 (≥ 3:1 au-delà de 24 px).
- Un seul bouton rouge visible par écran, à 1440 px comme à 375 px.
- À 375 px : pas de défilement horizontal, en-tête sur une ligne, cibles tactiles ≥ 44 px.
- Navigation clavier : focus visible, aucun `<a>` contenant un `<button>`.
- Pages de paiement (`payment/*`, `quote/pay`) non modifiées : elles appartiennent au chantier Payvite.
