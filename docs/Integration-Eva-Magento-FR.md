# Document d'intégration — Module Eva pour Magento

**Version 1.1 — 2026**

---

## Table des matières

1. [Mise en contexte](#mise-en-contexte)
2. [À propos](#à-propos)
3. [Prérequis](#prérequis)
4. [Installation](#installation)
5. [Ajout de l'attribut manuel (optionnel)](#ajout-de-lattribut-manuel-optionnel)
6. [Configuration](#configuration)
7. [Usage](#usage)
8. [Suivi des livraisons (webhooks)](#suivi-des-livraisons-webhooks)
9. [Démonstration](#démonstration)
10. [Assistance](#assistance)

---

## Mise en contexte

Cette documentation décrit l'intégration du module d'Eva Global Corp., ci-après « Eva », à
Magento d'Adobe Commerce pour permettre la livraison rapide des commandes en ligne. Elle
présente les étapes techniques nécessaires à la mise en place et au bon fonctionnement de la
solution.

Le module ajoute Eva comme méthode de livraison à la caisse : le prix est calculé en temps réel
selon l'adresse du client et le contenu du panier, la livraison est réservée automatiquement
lorsque la commande est marquée prête pour la livraison (création de l'expédition), et le
statut de la livraison est mis à jour en continu dans les notes de la commande Magento.

## À propos

Eva est une entreprise québécoise de livraison rapide, active à travers la province et
partenaire de nombreux détaillants. Sa plateforme permet la traçabilité en temps réel et une
gestion optimisée des livraisons. Bien qu'internationale, Eva conserve une forte présence
locale et s'engage auprès de la communauté québécoise.

## Prérequis

- Magento 2.4.x (testé sur 2.4.8), PHP 8.2 à 8.4
- Un jeton d'API fourni par Eva pour chaque environnement :
  - **Staging** (tests, sans vrais chauffeurs ni frais) : `https://api.athena.staging.goeva.com`
  - **Production** (livraisons réelles) : `https://api.goeva.com`
- Le site doit être accessible en HTTPS depuis Internet pour recevoir les mises à jour de
  statut (webhooks).

## Installation

Exécuter les commandes suivantes à la racine de l'installation Magento :

```bash
bin/composer require goevacom/magento-integration
bin/magento module:enable GoEvaCom_Integration
bin/magento setup:upgrade
bin/magento cache:flush
```

Vérifier que le module apparaît dans la liste :

```bash
bin/magento module:status
```

Le module `GoEvaCom_Integration` doit se trouver dans la liste des modules activés. L'attribut
de produit « Livraison Express » (`is_eva_deliverable`) est créé automatiquement lors du
`setup:upgrade`.

## Ajout de l'attribut manuel (optionnel)

Si jamais l'attribut ne s'est pas ajouté automatiquement, exécuter la commande suivante :

```bash
bin/magento evadelivery:attribute:create
```

Pour supprimer l'attribut (mise à jour ou désinstallation) :

```bash
bin/magento evadelivery:attribute:remove
```

## Configuration

1. Aller au panneau d'administration, ensuite « Stores » puis « Configuration ».
2. Trouver le sous-menu « Sales », ensuite « Delivery Methods » (méthodes de livraison), et
   descendre jusqu'à la section « Eva ».

![Configuration Eva dans l'admin Magento](images/admin-eva-config.png)

| Champ | Portée | Description |
| --- | --- | --- |
| Enabled | par site/vue magasin | Active ou désactive Eva à la caisse. À activer uniquement pour les magasins offrant la livraison express. |
| Title / Method Name | par site/vue magasin | Libellés affichés dans les colonnes de la méthode de livraison à la caisse. |
| Allowed Delivery Zones | par site/vue magasin | Zones où Eva est offerte : préfixes RTA (ex. `H3B, H2X`) ou codes postaux complets, séparés par des virgules ou des retours de ligne. Vide = offert partout où Eva peut soumissionner. Permet un déploiement graduel. |
| Show Method if Not Applicable | par site/vue magasin | « Yes » = lorsque la destination est hors zone ou le service momentanément indisponible, Eva s'affiche grisée avec un message explicatif (même comportement que les transporteurs standards) au lieu d'être masquée. |
| Out-of-Zone Message / Service Unavailable Message | par site/vue magasin | Messages affichés lorsque « Show Method if Not Applicable » est activé (destination hors zone / soumission momentanément indisponible, p. ex. hors des heures de service). |
| Fulfillment Mode | par site/vue magasin | « Whole cart » (défaut : Eva n'est offerte que si **tous** les articles du panier sont livrables) ou « Per item » (panier mixte : Eva soumissionne et réserve uniquement les articles qui lui sont assignés — pour les sites où le client choisit un mode de livraison **par article**). |
| Per-Item Method Field / Per-Item Eva Values | par site/vue magasin | *Mode « Per item » seulement.* Nom du champ des articles portant le choix de livraison et valeur(s) signifiant « livrer cet article avec Eva » (insensible à la casse). Exemple : `shipping_method` (une colonne maison sur `quote_item`) et la valeur que postera la nouvelle option Eva (ex. `ShipByEva`). Vides par défaut. |
| Price Mode / Fixed Price | par site/vue magasin | « Live Eva quote » (défaut) : le prix réel soumissionné par l'API Eva s'affiche à la caisse. « Fixed price » : le marchand fixe lui-même le prix de livraison (0 = livraison gratuite) ; Eva facture le coût réel de la course — l'écart est la marge ou la subvention du marchand. |
| Run in Production | globale | « No » = environnement staging (commandes de test, aucun frais). « Yes » = environnement de production (livraisons réelles). Chaque environnement nécessite un jeton distinct, car ils sont indépendants. |
| Production Token / Staging Token | globale | Jeton d'API unique fourni par Eva, partagé par tous les magasins. Le champ affiché suit le mode sélectionné. Le jeton est masqué dans l'admin et chiffré en base de données. |
| Validate Token | globale | Vérifie la validité du jeton sans avoir à enregistrer la configuration. |

Lors de l'enregistrement de la configuration (ou d'un clic sur « Validate Token »), le module
valide le jeton auprès d'Eva (appel en lecture seule). L'adresse de rappel du site est **fixe** :
`https://votre-site/evadelivery/webhook` (affichée par le bouton « Validate Token »). **La
communiquer à l'équipe Eva**, qui l'enregistre de son côté avec le jeton d'API comme clé — le
module ne modifie jamais cette inscription lui-même.

![Validation du jeton réussie](images/admin-validate-token.png)

3. **Adresse d'expédition (obligatoire).** Aller sur « Stores », « Configuration », « Sales »,
   puis « Shipping Settings » et « Origin ». Remplir la rue, la ville, la province et le code
   postal : c'est l'adresse de cueillette transmise à Eva. Renseigner également le nom et le
   téléphone du magasin sous « General » → « Store Information » (contact de cueillette pour le
   chauffeur). **Si ces informations ne sont pas remplies, Eva n'apparaîtra pas comme option de
   livraison.**

4. **Marquer les produits** pour lesquels la livraison express avec Eva doit s'appliquer, en
   allant dans « Catalog », puis « Products », et en sélectionnant chaque produit. Mettre
   l'attribut « Livraison Express » à « Yes ». Si l'option n'apparaît pas sur la fiche du
   produit, elle pourrait être cachée dans la section des attributs au bas de la page, ou il
   faut l'ajouter en cliquant sur « Add Attribute ». Si l'attribut n'existe nulle part, voir la
   section [Ajout de l'attribut manuel](#ajout-de-lattribut-manuel-optionnel).

### Plusieurs magasins (un seul jeton, plusieurs adresses de cueillette)

Les détaillants ayant plusieurs magasins (sites/vues magasin Magento) partagent **un seul
jeton Eva**, tandis que chaque magasin expédie depuis sa propre adresse :

1. Enregistrer le jeton une seule fois à la portée « Default Config ».
2. Pour chaque site/vue magasin, changer la portée de configuration et définir sa propre
   adresse d'origine (« Shipping Settings » → « Origin » : l'adresse de cueillette Eva) ainsi
   que le nom et le téléphone du magasin (« Store Information » : le contact de cueillette
   transmis au chauffeur).
3. Activer « Enabled » magasin par magasin : les magasins qui n'offrent pas la livraison
   express laissent simplement Eva désactivé.
4. Au besoin, définir « Allowed Delivery Zones » par magasin pour limiter les RTA et codes
   postaux desservis pendant le déploiement graduel.

Les soumissions et les réservations utilisent toujours l'adresse d'origine du magasin où le
client magasine : le prix reflète la distance depuis ce magasin, calculé en temps réel par la
plateforme Eva.

**Comment modifier une valeur par magasin dans l'admin :** sur la page de configuration,
utiliser le sélecteur de portée en **haut à gauche** (affiché « Default Config » par défaut) et
choisir la vue magasin. Décocher ensuite « Use Default » à côté du champ, saisir la valeur,
« Save Config », puis vider la cache (« System » → « Cache Management » → « Flush Magento
Cache »). À noter : la portée « Default Config » affiche les valeurs globales — il est normal
que « Allowed Delivery Zones » y soit vide alors que chaque vue magasin possède sa propre
liste. Les champs de jeton et d'environnement n'apparaissent qu'à « Default Config », car ils
sont globaux.

## Usage

L'option Eva s'affiche lorsque **tous** les articles du panier sont marqués comme livrables
par Eva (mode « Whole cart » ; en mode « Per item », seuls les articles **assignés à Eva**
comptent — un article en ramassage en magasin ne masque pas l'option), qu'un **code
postal** de destination est connu et que celui-ci se trouve dans les
zones autorisées du magasin (champ « Allowed Delivery Zones », si renseigné). Le code postal
suffit : le bloc « Estimer les frais de livraison » du panier, qui n'envoie ni rue ni ville,
obtient déjà le prix Eva en temps réel. Le prix affiché est la soumission en direct d'Eva
pour cette adresse et ce panier (poids et quantités transmis automatiquement).

Le client peut également ajouter des instructions de livraison : le champ « Delivery
Instructions » apparaît dès que la méthode Eva est sélectionnée. La note est transmise au
chauffeur.

![Option Eva et instructions de livraison à la caisse](images/checkout-eva-method.png)

La demande de livraison est envoyée à Eva **au moment où la commande est marquée prête pour
la livraison**. Le déclencheur est configurable (« Booking Trigger ») :

- **À la création de l'expédition** (par défaut — le comportement historique, bouton
  « Ship » ou création d'expédition par l'OMS/système d'expéditeurs) : une course par
  **expédition**, référencée par le numéro d'expédition (voir ci-dessous). **C'est le
  déclencheur recommandé pour les marchands multi-expéditeurs** : une commande se divise en
  plusieurs expéditions et chaque course Eva doit référencer la sienne — jamais le numéro de
  commande entier. Les statuts par article de Magento (« Ordered » → « Shipped » dans la
  grille « Items Ordered ») suivent alors automatiquement, article par article.
- **À l'arrivée d'un statut de commande** (sur sélection) : la course est réservée dès que
  la commande passe au statut configuré (« Booking Trigger Status »). Le marchand
  sélectionne un de **ses statuts existants** — par exemple un statut « prêt pour
  ramassage ». Le module ne crée ni ne modifie **aucun** statut de commande ;
  tant qu'aucun statut n'est sélectionné (champ requis), aucune réservation ne part. Le
  changement de statut peut venir d'un commis (commentaire de commande), de la
  synchronisation POS ou de toute intégration qui enregistre la commande. Une course par
  **commande**, référencée par le numéro de commande entier — à réserver aux marchands qui
  n'ont qu'un seul expéditeur et ne divisent jamais leurs commandes.

Le lien de suivi et les instructions de livraison apparaissent alors dans les notes de la
commande.

**Numéro de référence Eva (configurable)** : le réglage « Eva Reference Number » choisit le
numéro envoyé à Eva comme `order_number` (celui des SMS/courriels de suivi et de
l'identification du colis en magasin) : le **numéro d'expédition** (défaut — chaque
expédition a sa propre référence) ou le **numéro de commande Magento** (toutes les
expéditions d'une commande partagent la même référence — pour les marchands dont les commis
ne manipulent que le numéro de commande). Les deux numéros voyagent de toute façon dans les
métadonnées de la course (`magento_order_number`, `magento_shipment_number`).

**Suivi de progression (optionnel)** : deux réglages, « Status When Driver Picks Up » et
« Status When Delivered », appliquent un statut **existant du marchand** à la commande quand
le chauffeur récupère la marchandise (événement 2) et quand la livraison est confirmée
(événement 3). Statut seulement — l'état (state) de la commande et le flux de travail ne sont
jamais modifiés. Vides par défaut : le statut reste inchangé. Sur la démo : « Out for
Delivery » puis « Delivered » (statuts du site de démonstration, comme le ferait
le marchand).

![Note de commande avec lien de suivi Eva](images/admin-order-eva-note.png)

**En mode « expédition », une livraison Eva est réservée par expédition (shipment)** : une
commande remplie en
plusieurs expéditions (inventaire multiple, expédition partielle) réserve une course par
expédition, chacune contenant uniquement les articles de cette expédition. Le **numéro
d'expédition** est la référence partagée avec Eva : c'est ce numéro qui apparaît dans les
communications client d'Eva (SMS/courriel de suivi) et qui sert à identifier le colis en
succursale — distinct du numéro de commande Magento, transmis quant à lui dans les
métadonnées de la course avec la langue du client (selon la langue de la vue magasin).
En mode « Per item », seules les expéditions contenant des articles assignés à Eva
déclenchent une réservation (et la course ne contient que ces articles) : une expédition
composée d'articles en ramassage ou en colis est simplement ignorée.

Chaque événement de livraison (répartition, chauffeur en route, marchandise ramassée —
« départ », livrée, annulée…) est consigné **sur l'expédition elle-même** (son journal de
commentaires) en plus de l'historique de la commande : chaque expédition d'une commande
multi-expéditeurs porte ainsi sa propre trace de livraison, et les statuts par article de
Magento (« Ordered » → « Shipped ») suivent automatiquement. Les deux réglages de statut de
commande (ramassage/livraison) restent optionnels et valent « aucun changement » par défaut —
recommandé pour les marchands multi-expéditeurs, où le statut de commande global ne peut pas
refléter chaque expédition.

Si la réservation échoue (jeton invalide, adresse hors zone, panne réseau), le changement de
statut (ou l'expédition) est annulé et un message d'erreur est présenté dans
l'administration, ce qui évite qu'une commande soit marquée prête ou expédiée sans livraison
associée. La réservation n'est effectuée qu'une seule fois par commande (ou par expédition).

### Annulation dans les deux sens

- **Magento → Eva** : annuler la commande dans Magento (bouton « Cancel », REST ou toute
  intégration) annule automatiquement la ou les courses Eva réservées, avec la raison dans
  le dossier Eva. Si Eva ne peut plus annuler (chauffeur déjà en route avec le colis), la
  commande Magento est quand même annulée et une note invite à contacter le répartiteur.
- **Eva → Magento** : si Eva annule la course (répartition, imprévu chauffeur), le webhook
  (événement 4) consigne la raison dans l'historique, efface les références de course pour
  permettre une nouvelle réservation (repasser la commande au statut déclencheur réserve
  une nouvelle course) et, lorsque la commande entière était livrée par Eva (mode « panier
  entier ») et qu'elle est encore annulable, annule la commande Magento. Une commande mixte
  (mode « par article ») n'est jamais annulée automatiquement : les articles en ramassage
  ou en colis suivent leur cours.

## Suivi des livraisons (webhooks)

Chaque changement de statut de la livraison est transmis par Eva au site
(`https://votre-site/evadelivery/webhook`) et consigné automatiquement dans l'historique de la
commande :

| Événement | Description |
| --- | --- |
| 8 | La commande est en cours d'attribution à un chauffeur |
| 7 | Le chauffeur a accepté la commande |
| 1 | Le chauffeur est arrivé au point de cueillette |
| 2 | Le chauffeur a récupéré la commande |
| 3 | La commande a été livrée |
| 4 | La commande a été annulée (avec raison) |
| 5 | Validation du client échouée — retour au magasin |
| 6 | La commande a été retournée au magasin (avec raison) |
| 9 | Photo de preuve de livraison (avec lien) |

Les appels sont authentifiés : Eva transmet la clé enregistrée dans l'en-tête `Authorization`
et le module rejette tout appel dont la clé ne correspond pas au jeton configuré.

![Historique de commande avec les événements Eva](images/admin-order-webhook-history.png)

## Démonstration

Le flux complet a été validé de bout en bout sur une installation Magento 2.4.8 :

1. Produits de démonstration créés (perceuse, peinture, vis — livrables par Eva; barbecue —
   non livrable).
2. Jeton validé depuis la configuration (bouton « Validate Token ») et adresse de rappel
   enregistrée côté Eva.
3. À la caisse, avec une adresse à Montréal, l'option « Eva Local Delivery » s'affiche avec le
   prix en temps réel (14,00 $ CA dans la démonstration). Avec le produit non livrable dans le
   panier, l'option Eva disparaît, tel qu'attendu.
4. Instructions de livraison saisies, commande complétée, puis expédiée depuis
   l'administration : la livraison est réservée chez Eva et le lien de suivi apparaît dans les
   notes de la commande.
5. Les événements de livraison (attribution, acceptation, cueillette, livraison) sont reçus en
   temps réel et consignés dans l'historique de la commande, comme montré ci-dessus.

**Note sur le mode succursale :** pour les marchands à site unique où la succursale est
choisie par le client via un localisateur de magasins (persistée en cookie), le
plugin offre un mode natif **« Cookie localisateur de magasins »**, entièrement
configurable depuis l'admin, **sans aucun code côté marchand** : nom du cookie (ex.
`store_number`), définitions des succursales en JSON (adresse de cueillette,
contact, zones RTA desservies, succursale active ou non) et succursale par défaut. Au
devis, la succursale est lue dans le cookie de la requête ; au placement de la commande,
elle est figée sur la commande ; à la réservation (création de l'expédition en admin, où
le cookie client n'existe pas), elle est relue depuis la commande. Ce mode a été validé
de bout en bout (commande multi-expéditions → une course par expédition depuis la bonne
succursale → webhooks de statut jusqu'à la livraison). Les mécanismes de sélection plus
exotiques restent intégrables via une préférence `di.xml` sur l'interface de résolution
d'origine.

## Assistance

Pour toute question concernant la plateforme Eva ou le module d'intégration Magento, il suffit
de contacter l'équipe Eva. L'assistance tout au long de l'intégration du module Eva à Magento
d'Adobe Commerce est offerte sans frais.

**Raphaël Gaudreault** — Directeur général
+1-514-543-3667 poste 6406 — raphael.gaudreault@goeva.com

**Viktor Kuts** — Développeur
+1-514-543-3667 poste 6406 — viktor.kuts@goeva.com

goeva.com — +1-514-543-3667 — contact.quebec@goeva.com
Place Desjardins, case postale 1253, Montréal (Québec) H5B 1C3, Canada

---

*Les destinataires sont les partenaires d'Eva Global Corp., ses affiliés, ses employés, ses
partenaires. Toute représentation ou reproduction intégrale ou partielle faite sans le
consentement d'Eva Global Corp. est illicite. Il en est de même pour la traduction,
l'adaptation, la transformation, l'arrangement ou la reproduction par un procédé quelconque.
Tout contrevenant sera passible de poursuites en vertu de la Loi sur le droit d'auteur
(LRC 1985, chapitre C-42).*

*© 2026 Eva Global Corp.*
