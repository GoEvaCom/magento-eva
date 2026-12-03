# Implémentation de référence — démo

**Version 1.2.0 — Octobre 2026**

Implémentation **démontrée en démo** : un Magento 2.4.8 reproduisant les mécanismes d'un
grand détaillant multi-succursales (méthode de livraison choisie **par article** au panier,
succursale persistée en **cookie** par le localisateur de magasins), sur lequel le module Eva
est branché **par configuration seulement** — aucun code côté marchand. À prendre comme exemple de départ : pour transposer
sur votre Magento, seuls les paramètres changent (section 4).

> Environnement : toujours **staging** (« Run in Production » = No) pendant l'intégration.

---

## 1. Configuration de la démo

**Stores → Configuration → Sales → Delivery Methods → Eva** (portée « Default Config ») :

| Champ | Valeur démo | Ce que ça branche |
| --- | --- | --- |
| Enabled | Yes | — |
| Run in Production | No | Staging d'Eva (`api.athena.staging.goeva.com`). |
| Staging Token | *(fourni par Eva)* | Un jeton pour tout le site; validé à la sauvegarde, chiffré en base de données. |
| Price Mode / Fixed Price | Fixed / `14.99` | Prix affiché au client (`quote` = prix Eva en direct). |
| Booking Trigger | When a shipment is created | Une course Eva **par expédition**. |
| Eva Reference Number | Shipment number | Numéro vu par le client (SMS/courriels Eva) et en magasin. |
| Status When Driver Picks Up | `out_for_delivery` | Statut **existant du marchand**, optionnel. |
| Status When Delivered | `delivered` | Statut **existant du marchand**, optionnel. |
| Fulfillment Mode | Per item | Panier mixte : Eva ne livre que les articles qui lui sont assignés. |
| Per-Item Method Field | `shipping_method` | Champ `quote_item` **déjà présent** sur le site. |
| Per-Item Eva Values | `ShipByEva` | Valeur signifiant « livrer avec Eva ». |
| Branch Resolution Mode | Store-locator cookie | Cueillette selon la succursale du client. |
| Branch Cookie Name | `store_number` | Cookie **déjà existant** du localisateur de magasins. |
| Default Branch | `102` | Si le cookie est absent. |
| Branch Definitions | JSON ci-dessous | Succursale → adresse, téléphone, RTA, active. |
| Show Method if Not Applicable | Yes | Hors zone : Eva grisée avec message, pas cachée. |

**Branch Definitions** (extrait) :

```json
{
    "102": {
        "name": "Succursale Sainte-Catherine",
        "address": "1000, Route 132, Sainte-Catherine, QC, J5C 1V9",
        "phone": "450-555-0132",
        "zones": ["J5A", "J5B", "J5C", "J5R", "J6K", "J4P", "J4R", "J4S", "J4T", "J4V", "J4W", "J4X", "J4Y", "J4Z"],
        "active": true
    }
}
```

## 2. Les flux

### 2.1 Soumission et commande (panier mixte, succursale cookie)

```mermaid
sequenceDiagram
    autonumber
    actor C as Client
    participant M as Magento (module Eva)
    participant E as API Eva

    C->>M: Panier : perceuse = ShipByEva, abri d'auto = Ramassage
    Note over M: Cookie store_number = 102<br/>→ cueillette Succursale Sainte-Catherine
    C->>M: Code postal destination (J4W…)
    M->>M: RTA dans les zones de la succursale ?
    M->>E: POST /api/v3/rides/quotes (articles Eva seulement)
    E-->>M: Prix
    M-->>C: « Eva Local Delivery » affichée (prix fixe 14,99 $)
    C->>M: Note de livraison + commande
    Note over M: Figé sur la commande :<br/>succursale (eva_pickup_branch),<br/>eva_delivery = true/false par article
```

### 2.2 Réservation par expédition et suivi webhook

```mermaid
sequenceDiagram
    autonumber
    actor A as Admin / ERP
    participant M as Magento (module Eva)
    participant E as API Eva
    actor D as Chauffeur

    A->>M: Créer l'expédition (Ship / POST /V1/order/:id/ship)
    Note over M: Seuls les articles eva_delivery = true participent.<br/>Expédition ramassage/colis → ignorée (aucune course).
    M->>E: POST /api/v3/rides (réf = nº d'expédition,<br/>cueillette = succursale de la commande)
    E-->>M: ride_id + tracking_url
    Note over M: Persistés sur l'expédition,<br/>commentaire d'historique avec lien de suivi.<br/>Échec API → l'expédition est refusée (rien d'orphelin).

    loop Événements de la course
        D->>E: Accepté (7) / Ramassé (2) / Livré (3) / Photo (9)…
        E->>M: POST /evadelivery/webhook (jeton dans Authorization)
        M-->>E: 200 {"received": true}
        Note over M: Commentaire sur la commande ET l'expédition concernée.<br/>Ramassé → statut out_for_delivery (config).<br/>Livré → statut delivered (config).
    end
```

### 2.3 Annulation Magento → Eva

```mermaid
sequenceDiagram
    autonumber
    actor A as Admin
    participant M as Magento (module Eva)
    participant E as API Eva

    A->>M: Annuler la commande
    M->>E: Annulation de chaque course réservée (avec raison)
    alt Eva peut encore annuler
        E-->>M: OK
        E->>M: Webhook événement 4 (écho)
        Note over M: Reconnu comme écho (raison « cancelled in Magento »)<br/>→ simple confirmation dans l'historique.
    else Course trop avancée
        E-->>M: Refus
        Note over M: Noté dans l'historique,<br/>l'annulation Magento n'est pas bloquée.
    end
```

### 2.4 Annulation Eva → Magento

```mermaid
sequenceDiagram
    autonumber
    participant E as API Eva
    participant M as Magento (module Eva)
    actor A as Admin

    E->>M: Webhook événement 4 (annulée côté Eva)
    M->>M: tracking_id = course au dossier ? (garde anti-périmé)
    Note over M: eva_ride_id / eva_tracking_url effacés<br/>→ la commande peut être re-réservée.
    alt Commande entièrement Eva (whole cart) et encore annulable
        M->>M: La commande est annulée (miroir)
    else Commande mixte (per item)
        Note over M: Jamais annulée automatiquement —<br/>commentaire d'historique seulement.
    end
    A->>M: Au besoin : re-expédier / repasser au statut déclencheur
```

Les 12 événements webhook, le contrat de payload et l'authentification sont dans le
[README](../README.md#webhooks). À retenir : l'événement 10 (position du chauffeur) est
acquitté sans traitement, et l'événement 12 (remise du chauffeur) n'est **pas** une
annulation — la course est redistribuée par Eva.

## 3. Cas de tests d'intégration

Exécutables sur staging avec vos succursales de test (définies dans *Branch Definitions*)
et des adresses de destination dans leurs zones. Matrice d'acceptation :

| # | Cas | Préparation | Action | Résultat attendu |
| --- | --- | --- | --- | --- |
| T1 | Soumission en zone | Cookie succursale `102`, article Eva au panier | Estimer la livraison avec un code postal desservi (ex. `J4W`) | Eva s'affiche avec le prix; champ « instructions de livraison » à la caisse |
| T2 | Hors zone | Idem | Code postal non desservi (ex. `H3B`) | Eva grisée avec le message hors-zone (jamais de course) |
| T3 | Succursale inactive / cookie inconnu | Cookie `107` (inactive) ou valeur inconnue sans défaut | Estimer la livraison | Eva grisée; aucun appel de réservation possible |
| T4 | Changement de succursale | Passer du cookie `102` à `98` | Re-estimer la même destination | Zones et adresse de cueillette suivent la nouvelle succursale |
| T5 | Panier mixte (per item) | 1 article `ShipByEva` + 1 article « ramassage » | Mettre à jour le panier, commander | Eva ne quote que son article; chaque article porte `eva_delivery` figé |
| T6 | Réservation par expédition | Commande T5 payée | Expédier **l'article Eva** | Course créée, réf = nº d'expédition; `ride_id` + lien de suivi sur l'expédition et dans l'historique |
| T7 | Expédition sans article Eva | Commande T5 | Expédier l'article « ramassage » | **Aucune** course créée, aucune erreur |
| T8 | Multi-expéditions | Commande avec 2 articles Eva | Expédier en 2 fois | 2 courses distinctes, chacune référencée par son nº d'expédition |
| T9 | Échec de réservation | Jeton invalide ou API indisponible | Expédier | L'expédition est refusée avec message admin; rien de persisté |
| T10 | Suivi webhook | Course T6 active | Faire progresser la course côté Eva (7, 2, 3) | Commentaires horodatés sur commande + expédition; statuts `out_for_delivery` puis `delivered` appliqués |
| T11 | Photo de preuve | Course livrée | Événement 9 | URL de la photo dans l'historique |
| T12 | Annulation Magento → Eva | Course T6 active | Annuler la commande | Course annulée chez Eva; écho (événement 4) reconnu comme confirmation |
| T13 | Annulation Eva → Magento | Course T6 active | Annuler la course côté Eva | Références effacées; commande mixte **non** annulée (commentaire seulement); commande 100 % Eva annulée en miroir |
| T14 | Re-réservation après annulation | Suite de T13 | Re-expédier les articles | Nouvelle course, nouvelles références |
| T15 | Webhook non authentifié | — | POST sans jeton / mauvais jeton | `401`, aucun traitement |
| T16 | Webhook périmé | Course re-réservée (T14) | Événement 4 portant l'**ancien** `tracking_id` | Ignoré (garde anti-périmé) : la nouvelle course reste intacte |
| T17 | Événement position | Course active | Événement 10 | Acquitté `200`, aucun commentaire créé |
| T18 | Déclencheur par statut *(variante)* | Booking Trigger = statut, choisir un statut existant | Passer la commande au statut | Une course pour la commande entière, réf = nº de commande |
| T19 | Numéro de référence | Eva Reference Number = Order number | Expédier | Le client voit le nº de commande; les deux numéros dans les métadonnées de la course |
| T20 | Validation du jeton | — | Bouton *Validate Token* | Succès + URL webhook à transmettre à l'équipe Eva; jeton invalide → erreur claire |

## 4. Transposer chez vous

Seuls les **paramètres** changent :

1. Vos nom de champ et valeur(s) par article (*Per-Item Method Field / Eva Values*) — ou le
   mode « Whole cart » si le panier n'est pas mixte.
2. Vos statuts existants (déclencheur et statuts optionnels de progression) — le module ne
   crée aucun statut.
3. Vos succursales dans *Branch Definitions* — ou le mode « Per store view » si chaque magasin
   a son store view. Un mécanisme de sélection non exprimable en cookie se remplace par une
   préférence `di.xml` sur `GoEvaCom\Integration\Api\OriginResolverInterface`.
4. Le jeton staging, puis le jeton production au go-live.

## 5. Références

- [README](../README.md) — référence technique complète (EN) : configuration, contrat
  webhook, schéma BD, tests unitaires (`Test/Unit`, exécutés avec PHPUnit).
- [Integration-Eva-Magento-FR.md](Integration-Eva-Magento-FR.md) — document d'intégration (FR).

Eva offre une assistance gratuite tout au long de l'intégration — voir la section Assistance
du README.
