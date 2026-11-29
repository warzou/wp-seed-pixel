# WP Seed Pixel 0.8.1

La 0.8.1 sépare le canal de mise à jour des anciennes versions du canal des
nouvelles installations. Elle conserve le moteur 0.3.1, les formats de
récupération et les réglages d'optimisation de la 0.8.0. Les prérequis restent
WordPress 6.6 et PHP 8.1. Le contrôle du canal et du ZIP requiert ZipArchive.
Le [guide 0.8.0](ADMIN-0.8.0.md) reste applicable aux images, jobs et récupérations.

## Installer la 0.8.1

1. Attendre la fin des jobs et suspendre les nouveaux traitements pendant le
   remplacement. Vérifier le checkpoint des réglages, du code, des jobs, des
   médias et du stockage privé. Garder le ZIP exact de la 0.8.0 pour le retour.
2. Comparer le SHA-256 du ZIP 0.8.1 à celui publié dans la release GitHub.
   Choisir **Extensions → Ajouter une extension → Téléverser une extension**,
   puis confirmer le remplacement de Pixel. Utiliser le garde d'installation
   déjà qualifié sur PDE.
3. Vérifier la version active, les options, les jobs, les empreintes des
   témoins et l'état des sauvegardes privées. Conserver les préférences de
   mises à jour automatiques des sites.

Le canal des clients historiques reste sur 0.7.0. Un client 0.8.0 ne reçoit
donc pas la 0.8.1 dans sa liste native. Après le remplacement par ZIP, la 0.8.1
consulte `updates/managed.json` par défaut. Une offre ultérieure vérifiée paraît
dans **Extensions** avec le bouton WordPress **Mettre à jour maintenant**.

L'installation en arrière-plan nécessite à la fois la constante locale
`WP_SEED_PIXEL_ALLOW_AUTOMATIC_UPDATES` définie à la valeur booléenne `true`
et la sélection de Pixel pour les mises à jour automatiques dans WordPress.
La constante est absente par défaut. Les réglages d'optimisation d'images
sont indépendants du mécanisme de mise à jour.

## Publier le ZIP et ouvrir le canal

1. Intégrer le code qualifié puis publier la release finale `v0.8.1` avec le
   ZIP candidat et son fichier SHA-256. Laisser la release 0.8.0, le statut
   GitHub « Latest » et le manifeste historique inchangés.
2. Retélécharger le ZIP réellement servi. Vérifier l'identité, la taille et
   le SHA-256, puis relever la date UTC de `published_at` dans l'API GitHub.
3. Avec le même ZIP vérifié, installer volontairement sur PDE, vérifier, puis
   faire de même sur TherapsyCorporel. À ce stade, l'absence d'offre managed
   est attendue. Vérifier que les deux sites utilisent le canal par défaut
   et que l'automatisation reste désactivée.
4. Vérifier la date du manifeste candidat `dist/managed.json`. Si nécessaire,
   le régénérer avec la date UTC effective et le même paquet. Publier ce
   seul manifeste sous `updates/managed.json`. Contrôler le fichier servi et
   actualiser la recherche de mises à jour sur les deux sites. La 0.8.1 doit
   être reconnue comme courante. Les offres ultérieures ne demanderont plus
   de téléversement ZIP sur les clients du nouveau canal.

## Revenir en arrière

Pour retirer une offre, rétablir le commit précédent du manifeste managed.
Pour la première publication du canal, cela retire le fichier. Vérifier la
réponse publique. Le client relit le manifeste avant le téléchargement,
même en présence d'une offre précédemment mise en cache. Garder les releases
et leurs empreintes pour les restaurations.

Pour revenir sur un site, utiliser le ZIP 0.8.0 vérifié et le remplacement
natif, avec le garde propre à l'hébergement si nécessaire. Confirmer la
réactivation et comparer réglages, jobs, médias, récupérations et
préférences au checkpoint. Une divergence des données suspend le retour
arrière. Une restauration de base ou de médias exige un diagnostic et une
décision séparés.
