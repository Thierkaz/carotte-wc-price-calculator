=== Carotte WC Price Calculator ===
Contributors: carotte
Requires at least: 6.5
Requires PHP: 8.1
Requires Plugins: woocommerce
Stable tag: 0.2.0
License: GPL-2.0-or-later

Calcul du prix normal des produits simples et des variations au poids.

== Utilisation ==
Dans l'éditeur classique WooCommerce, renseigner :
- Prix rapporté à l'unité (_carotte_price_per_unit) : ex. 12,50 €/kg.
- Conditionnement (_carotte_unit) : ex. 3,6 Kg ou 250gr.
Le prix normal (_regular_price) est renseigné dès la saisie :
12,50 €/kg x 3,6 kg = 45,00 ; 12,50 €/kg x 250 g = 3,13.
Le calcul est vérifié à nouveau par le serveur lors de l'enregistrement.

Les champs sont fournis par le thème epicerie-carotte-eshop : ce plugin ne
les duplique pas et ne crée aucun champ supplémentaire.

Formats : virgule ou point décimal ; g, gr, gramme(s), gram(s), kg, kilo(s),
kilogramme(s), kilogram(s), sans distinction de casse. Espaces insécables
acceptés. Prix : nombre seul, euros, EUR, €, /kg ou par kg.
Un poids sans unité est interprété en kg. Le poids doit être strictement
positif ; un prix nul est accepté. Les valeurs négatives et les saisies
ambiguës (2 x 250 g, 3-4 kg, pièce, panier, €/g ou €/litre) sont refusées.
Aucun calcul d'un produit simple n'est fait à la seule ouverture de sa fiche. À l'enregistrement,
des valeurs valides font toujours autorité sur le prix normal manuel.
En cas de données invalides, le prix normal saisi est conservé et un message
explique l'absence de calcul. Les textes saisis dans les champs restent inchangés.

Les produits simples et les variations au poids sont traités, pas les produits
groupés ou externes. Les prix promotionnels et leurs dates restent gérés
par WooCommerce. Le plugin suit la précision monétaire et le séparateur
décimal de la boutique, sans modifier la configuration des taxes.
Pas de recalcul en masse, ni par import, REST API ou modification rapide.

== Produits variables au poids ==
1. Choisir le type « Produit variable ».
2. Renseigner le prix au kg dans « Prix rapporté à l'unité » du parent.
3. Créer un attribut « Poids », utilisable pour les variations :
   par exemple 250g | 500g | 1,2kg.
4. Générer les variations : leur prix normal est automatiquement enregistré.
   À 12 €/kg : 250g = 3 €, 500g = 6 €, 1,2kg = 14,40 €.
5. Modifier le tarif au kg ou le poids met à jour les champs des variations
   affichées. « Mettre à jour » sur le produit recalcule toutes ses variations,
   y compris celles des autres pages de l'onglet Variations.

Le calcul utilise l'attribut de poids de chaque variation, jamais le
conditionnement général du parent ni le poids d'expédition WooCommerce.
Les attributs locaux et globaux sont pris en charge. Pour les attributs globaux,
le libellé du terme est utilisé (1,5 kg), et non son slug (1-5-kg).
Les valeurs avec une unité g/gr/kg permettent la détection automatique.
Les nombres sans unité sont acceptés en kg uniquement dans un attribut
nommé « Poids » ou « Weight » : une taille 42 ne devient pas un poids.
Les autres attributs, comme la couleur, ne changent pas le calcul.

Un seul attribut pondéral doit être identifiable. Si plusieurs attributs
représentent des poids, si la sélection est « N'importe quel poids », si le
tarif au kg manque ou si le poids est ambigu, le prix saisi est conservé.
Un message dans la ligne de variation explique l'absence de calcul.

Les actions AJAX de génération et de sauvegarde utilisent le tarif au kg
actuellement saisi, même avant la sauvegarde du parent. Cela ne sauvegarde
pas silencieusement le tarif parent : terminer par « Mettre à jour » pour
conserver ce tarif et harmoniser toutes les variations.
Sans JavaScript, le serveur utilise le tarif déjà enregistré lors des
actions AJAX ; la sauvegarde complète du produit applique le nouveau tarif.
Les prix min/max du parent et ses caches sont synchronisés par WooCommerce.
Aucun recalcul global n'a lieu lors de l'activation ou de la mise à jour du plugin.

== Environnement de développement et de test ==
Même organisation que carotte-wc-pickup-scheduler :
- Sources : /home/thierry/wordpress-dev/wp-content/plugins/carotte-wc-price-calculator
- Montage dédié dans /home/thierry/epicerie-carotte-wp/docker-compose.yml.
- Instance Carotte : http://localhost:8090

Depuis /home/thierry/epicerie-carotte-wp :
docker compose up -d --no-deps --force-recreate wordpress
docker compose exec -u www-data wordpress wp plugin activate carotte-wc-price-calculator

La recréation applique le montage sans supprimer les volumes de données.
Elle nécessite Docker disponible et la base de données déjà démarrée.
Sinon, démarrer d'abord la stack avec docker compose up -d --build.
Installation classique possible en copiant le dossier du plugin dans
wp-content/plugins puis en l'activant dans Extensions.

== Tests ==
Depuis le dossier du plugin :
npm ci
npm test
npm run check
npm run test:php

Sans PHP sur l'hôte, depuis /home/thierry/epicerie-carotte-wp :
docker compose exec -u www-data wordpress php /var/www/html/wp-content/plugins/carotte-wc-price-calculator/tests/run.php
docker compose exec -u www-data wordpress php -l /var/www/html/wp-content/plugins/carotte-wc-price-calculator/carotte-wc-price-calculator.php
docker compose exec -u www-data wordpress php -l /var/www/html/wp-content/plugins/carotte-wc-price-calculator/includes/class-calculator.php
docker compose exec -u www-data wordpress php -l /var/www/html/wp-content/plugins/carotte-wc-price-calculator/includes/class-plugin.php

Les tests PHP autonomes utilisent des doublures WooCommerce ; ils ne remplacent
pas la vérification dans une vraie boutique :
1. Simple : 12,50 €/kg et 3,6 Kg => prix normal 45,00.
2. Remplacer le poids par 250gr => 3,13 ; enregistrer et rouvrir.
3. Tester panier ou 2 x 250 g : prix conservé et avertissement.
4. Variable : attribut Poids 250g | 500g | 1,2kg et tarif 12 €/kg :
   génération => 3 €, 6 €, 14,40 €. Modifier le tarif puis sauvegarder le parent.
5. Tester promotion active, future et expirée : fonctionnement natif conservé.
6. Désactiver JavaScript, enregistrer un simple : même calcul côté serveur.

Tests d'intégration natifs (uniquement sur localhost dans Docker, produits
temporaires créés puis supprimés automatiquement) :
docker compose exec -T -e XDEBUG_MODE=off -e CAROTTE_INTEGRATION_TEST=1 -u www-data wordpress wp eval-file wp-content/plugins/carotte-wc-price-calculator/tests/integration.php
Ces tests couvrent la génération AJAX native, les attributs locaux/globaux,
les combinaisons poids/couleur, la sauvegarde des variations et du parent,
les promotions et les prix min/max. Ne pas les lancer en production.

== Build et distribution ==
Le dépôt Git du plugin est indépendant de wordpress-dev :
https://github.com/Thierkaz/carotte-wc-price-calculator

Après avoir committé les modifications, exécuter npm run build.
L'archive dist/carotte-wc-price-calculator-0.2.0.zip contient uniquement les
fichiers du plugin sous un dossier carotte-wc-price-calculator/.
Les tests, node_modules, scripts et fichiers GitHub sont exclus.

GitHub Actions valide PHP 8.1 à 8.4 et JavaScript, puis produit un ZIP sur main.
Un tag vX.Y.Z correspondant à la version de l'en-tête PHP publie une release
avec ce ZIP installable. Télécharger l'asset ZIP nommé comme le plugin, et
non l'archive automatique « Source code ».
Dans WordPress : Extensions > Ajouter une extension > Téléverser une extension,
sélectionner le ZIP, installer puis activer. Le thème doit fournir les champs
Carotte et WooCommerce doit être actif.

== Changelog ==
= 0.2.0 =
Calcul automatique des variations au poids, attributs locaux et globaux,
génération AJAX, tarif courant, recalcul complet à la sauvegarde du parent.
Tests d'intégration dans WooCommerce natif.

= 0.1.0 =
Première version : calcul kg/g pour produits simples.
