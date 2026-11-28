# WP Seed Pixel 0.8.0

## Installation et mise a jour

Installer le ZIP valide depuis les extensions WordPress sur un site simple.
Pour une mise a jour, sauvegarder et verifier la base, les fichiers publics,
le stockage prive de recuperation et le ZIP de retour exact. Ne pas
desinstaller Pixel. Attendre la fin des jobs et verifier les verrous, les
admissions et les taches planifiees. Utiliser un mecanisme de mise a jour
verifie pour l'hebergement. Aucune image existante n'est enrolee par
l'installation ; les options existantes ne sont pas remplacees.

Le minimum declare reste WordPress 6.6 et PHP 8.1. La recette de cette
version cible PHP-FPM 8.4 et ImageMagick 6 avec Imagick, GD pour les graphes
PNG concernes, zlib et, pour les archives, ZipArchive ou le support ZIP
WordPress compatible. Le remplacement transactionnel exige Linux,
des tables InnoDB, des verrous consultatifs SQL et un stockage local
permettant les operations atomiques et la synchronisation. Verifier la
capacite, le chemin prive hors racine web et le fonctionnement de WP-Cron.
Ne pas extrapoler a un multisite, un stockage externalise ou un autre pool
PHP sans qualification.

## Optimiser des PNG

Dans Medias, ouvrir Pixel et la politique PNG. Equilibre privilegie une
optimisation sans perte verifiee. Si cela ne suffit pas, il peut chercher
une palette adaptee et ne redimensionne qu'en dernier recours si autorise.
Le profil du pilote fixe une cible a 500 000 octets et un maximum de 256
couleurs. Agressif privilegie le poids ; Fidelite stricte refuse la perte
et peut depasser la cible. Les candidats ne garantissent ni gain, ni poids
maximal, ni approbation visuelle.

Le traitement automatique des nouveaux PNG exige une politique enregistree
et l'activation du traitement des nouveaux envois. Les modes avec perte
exigent leur propre opt-in automatique. Un changement de reglage ne lance
pas de retraitement retroactif.

Pour une intervention manuelle, ouvrir la fiche du media, preparer un
candidat, examiner l'apercu et accepter les consentements applicables avant
d'appliquer. Les provenances protegees sont bloquees en automatique. Le
parcours manuel exige un accord explicite pour les retirer ; le fichier
optimise ne doit plus etre presente comme l'original signe.

Le PNG transparent reste PNG. Examiner les contours sur fond clair et
sombre. Le chemin exceptionnel `WP_SEED_PIXEL_REVIEWED_ALPHA` est inactif
par defaut. Un operateur peut autoriser temporairement un media precis avec
une correspondance source/candidat SHA-256 validee, dimensions, poids et
palette epingles, et recuperation permanente. Aucune liste I01/I04 n'est
embarquee dans le ZIP. Refermer l'autorisation apres usage.

## Reprise et restauration

En cas d'interruption, reprendre le job depuis Pixel ; ne pas recreer les
fichiers ni modifier les tables manuellement. Les generations publiees
gardent leurs anciennes URL tant qu'elles sont conservees. Restaurer via
Pixel pour reverifier le graphe actif et retrouver l'original et ses
derives. La recuperation permanente occupe de l'espace. Elle ne doit pas
etre confondue avec une sauvegarde independante. Aucune purge ne fait
partie d'une mise a jour ou d'un rollback.

Pour revenir au code precedent, fermer les admissions, arreter les
nouvelles ecritures et verifier l'etat exact des jobs et generations avec
les manifestes et la sauvegarde. Remplacer uniquement le code via un
garde qualifie ; relire ensuite les options, jobs, recuperations et URL.
Ne jamais retablir la base a l'aveugle : si un etat n'est pas lisible par
l'ancien code, conserver les donnees et suspendre le retour arriere.

## Distribution

Le mecanisme Git reste lie au depot de confiance et aux versions stables
verifiees. Sans publication approuvee, distribuer uniquement le ZIP
epingle et son SHA-256 ; ne pas modifier le canal ni activer la mise a
jour automatique pour installer cette version.
