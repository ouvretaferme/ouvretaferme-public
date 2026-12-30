# Installer Ouvretaferme

Ces instructions montent un environnement de test sur votre machine. Elles ne conviennent pas à une production.

## Prérequis

- Git
- Docker, avec Docker Compose v2, et un compte qui a le droit de le lancer (groupe `docker` sous Linux)

Sans Docker, il faut Nginx, PHP 8.6 ou plus (extensions bcmath, curl, exif, fpm, gd, imagick, intl, mbstring, oauth, pdo_mysql, redis, xml, yaml), MySQL 8 et Redis. Le dossier `docker/` en donne la configuration.

## Installation

1. Cloner le dépôt :
   ```
   git clone https://github.com/ouvretaferme/ouvretaferme-public.git otf
   cd otf
   ```
2. Lancer l'installation :
   ```
   bash docker/install.sh
   ```
   Le script crée la configuration locale `main/secret.c.php` à partir de `main/secret-example.c.php` si elle n'existe pas encore, et garde celle qui existe. Il démarre les conteneurs, attend que MySQL réponde, remet la base au niveau du code, y pose les tables et les colonnes que vos modules ajoutent, puis le décor des tests, et affiche l'adresse du site et le compte de connexion. Le premier build prend quelques minutes.

   Le site répond sur le port 80, ou sur le premier port libre de 8080 à 8099 si le 80 est pris, et le script affiche l'adresse retenue. `OTF_PORT=8080 bash docker/install.sh` impose un port.

   Au premier démarrage, MySQL charge `docker/mysql/init/ouvretaferme.sql.gz`, l'archive que porte chaque version de ce dépôt : la base du site de démo, sans donnée personnelle, avec les structures et les comptes que lisent les tests. Le script joue ensuite les migrations que l'archive n'a pas reçues, ce qui met la base au niveau du code. Le script attend la fin du chargement jusqu'à 15 minutes, `OTF_MYSQL_TIMEOUT=<secondes>` allonge ce délai, et `docker compose -f docker/compose.yml logs -f mysql-otf` montre le chargement en cours. MySQL ne recharge pas l'archive tant que le volume `db` existe : `docker compose -f docker/compose.yml down -v` le supprime, et la relance du script recharge alors l'archive.

   Pour faire tourner une seconde installation sur la même machine, `OTF_SUFFIX=-essai bash docker/install.sh` lui donne ses propres conteneurs (`mysql-otf-essai`…) et ses propres volumes. Placer alors `OTF_SUFFIX=-essai` devant chaque commande `docker compose` de cette installation.

   La configuration locale se connecte telle quelle aux conteneurs. Le script y ajoute les clés que l'exemple ne porte pas, chacune tirée au hasard : celles du chiffrement, de la signature des ventes, des adresses qui rendent les PDF et des codes de l'API. Il tire aussi la paire de clés qui signe les jetons de l'API, `framework/api/private.pem` et `public.pem`. Il ne réécrit jamais une clé déjà posée : la changer rendrait illisible ce qu'elle a chiffré ou signé. Sans clé Mapbox, la cartographie ne s'affiche pas.
3. Après chaque mise à jour du dépôt, relancer `bash docker/install.sh`. Il remet la base au niveau du code en jouant les scripts de `migration/` qu'elle n'a pas encore reçus, y pose ce que vos modules ajoutent, puis n'écrit que ce qui manque au décor des tests. Pour arrêter l'installation sans la perdre, `docker compose -f docker/compose.yml stop` garde les conteneurs, que le script reconnaît à la relance. Après un `down`, il ne sait plus à qui est le volume `db` et donne la commande `up -d` qui redémarre les conteneurs sur un port libre, avant de le relancer.
4. Sans Docker, installer à la main : copier `main/secret-example.c.php` en `main/secret.c.php` et y remplacer les hôtes `mysql-otf` et `redis-otf` par ceux de votre machine, charger l'archive dans un MySQL vide par `gunzip < docker/mysql/init/ouvretaferme.sql.gz | mysql`, puis jouer `php framework/lime.php -e dev main/secret write=1`, qui tire les clés de la configuration locale, `php framework/lime.php -e dev data/upgrade`, `php framework/lime.php -e dev data/schema write=1` et `php framework/lime.php -e dev structure/fixture write=1` depuis la racine du dépôt, à refaire après chaque mise à jour, puis une fois `php framework/lime.php -e dev main/localLogin write=1`, qui affiche le compte de connexion. La paire de clés de l'API se tire une fois, par `openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:2048 -out framework/api/private.pem` puis `openssl pkey -in framework/api/private.pem -pubout -out framework/api/public.pem`, deux fichiers que seul l'utilisateur de PHP doit pouvoir lire.
5. Faire pointer les noms de dev vers votre machine, en ajoutant à `/etc/hosts` :
   ```
   127.0.0.1 www.dev-ouvretaferme.org site.dev-ouvretaferme.org api.dev-ouvretaferme.org media.dev-ouvretaferme.org
   ```
6. Ouvrir l'adresse que le script affiche, http://www.dev-ouvretaferme.org suivi du port retenu, et se connecter avec l'identifiant et le mot de passe qu'il affiche à la fin. Ce compte administre la structure du site de démo. Le script tire son mot de passe au premier passage, et les relances le gardent. Pour en tirer un autre :
   ```
   docker compose -f docker/compose.yml exec -w /var/www/otf php-fpm-otf php framework/lime.php -e dev main/localLogin write=1 new=1
   ```
   Le site ne répond que sous les noms de l'étape 5. Avec Docker, http://127.0.0.1 sur le même port n'affiche que l'adresse à ouvrir.

   Les liens « Essayer la démo » et « Explorer la ferme démo » mènent à la démo en ligne, https://www.testerouvretaferme.org, et non à cette installation.

Le code est monté dans les conteneurs : une modification se voit au rechargement de la page, sans rien relancer.

## Installer l'archive d'une structure

Le propriétaire d'une structure peut télécharger l'archive de ses données depuis Ouvretaferme, un fichier `.tar.gz` qui contient `commune.sql`, `structure.sql` et `LISEZMOI.txt`. Installez-la dans une installation neuve, à la version du code que nomme son `LISEZMOI.txt` :
```
bash docker/install.sh --archive <chemin du fichier .tar.gz>
```
Le script charge la base du site de démo, en retire les structures et les comptes et garde les référentiels (espèces, variétés, interventions, pays), que l'archive cite sans les contenir. Il charge ensuite l'archive, remet la base au niveau du code, sans décor des tests, et affiche à la fin le nom du premier administrateur de la structure, son identifiant et son mot de passe. L'archive ne contient aucune adresse e-mail : l'identifiant est une adresse inventée à partir du numéro du compte, à remplacer dans les réglages du compte. Une relance garde le mot de passe et ne l'affiche plus, la commande de la dernière ligne en tire un autre.

Une installation qui a déjà une base est refusée : `OTF_SUFFIX=-archive bash docker/install.sh --archive <chemin>` installe à côté, et chaque commande de cette installation garde alors `OTF_SUFFIX=-archive` devant elle. Après chaque mise à jour du dépôt, relancez le script sans `--archive`, comme à l'étape 3. Si le chargement s'arrête sur une erreur, le script le dit et donne la commande `down -v`, qui supprime l'installation et sa base : relancez ensuite le script avec `--archive`.

Sans Docker, dans un MySQL vide :
1. Copiez `main/secret-example.c.php` en `main/secret.c.php` et remplacez-y les hôtes `mysql-otf` et `redis-otf` par ceux de votre machine.
2. Chargez la base du site de démo par `gunzip < docker/mysql/init/ouvretaferme.sql.gz | mysql`.
3. Jouez `php framework/lime.php -e dev main/secret write=1`, qui tire les clés de la configuration locale, puis tirez la paire de clés de l'API comme à l'étape 4.
4. Jouez `php framework/lime.php -e dev main/localArchive:empty write=1`, qui retire les structures et les comptes du site de démo.
5. Chargez `commune.sql` par `mysql dev_ouvretaferme < commune.sql`.
6. Créez la base que nomme `php framework/lime.php -e dev main/localArchive:base` et chargez-y `structure.sql`.
7. Jouez `php framework/lime.php -e dev data/upgrade`, `php framework/lime.php -e dev data/schema write=1`, puis `php framework/lime.php -e dev main/localArchive write=1`, qui affiche le compte de connexion.

## Envoi des e-mails

Les e-mails partent par le serveur SMTP que la configuration locale déclare dans `\mail\MailSetting::$smtp`, sous la forme que donne `base/mail/secret-example.c.php`. La connexion est chiffrée par STARTTLS ou par TLS, et le certificat du serveur est toujours vérifié. Sans serveur déclaré, chaque e-mail est enregistré en erreur et ne part pas. En dev, seules les adresses de `\mail\MailSetting::$devSendOnly` reçoivent un e-mail.

## Arborescence

Le code des écrans et des traitements vit dans sept applications, des dossiers de premier niveau dont chaque sous-dossier est un package :

- `framework` : le cadriciel Lime (cœur, éditeur, stockage des fichiers, sessions, file de tâches, API, outils de développement)
- `base` : ce que partagent toutes les structures (structure, utilisateurs, équipe et temps de présence, réseaux, médias, notifications, produits, tableau de bord, saisie rapide, export d'une structure)
- `production` : la production (espèces et variétés, itinéraires techniques, séries, planning, cartographie, boite à outils, temps de travail, photos)
- `commercialisation` : la vente (ventes et factures, clients, catalogues, boutiques en ligne, AMAP, mercuriale de prix, paiements)
- `accounting` : la comptabilité (plan comptable, banque, caisse, journaux, immobilisations, emprunts, justificatifs, TVA, facturation électronique, bilans et déclarations, prévisionnel)
- `internal` : les traitements internes (sécurité, journal signé, migrations, agrégats, communication)
- `main` : l'application (pages principales, design system, site Internet, formation), avec sa configuration, `main/Lime.s.php`

À côté, `migration/` porte les scripts que `data/upgrade` joue pour mettre la base au niveau du code, et `docker/` la configuration des conteneurs.

Un package se découpe en dossiers :

- `lib` : les traitements métier
- `module` : la représentation de la base de données, engendrée depuis le fichier `.yml` du package
- `page` : les routes (`/plant/plant:create` appelle `crop/plant/page/plant.p.php`)
- `ui` : la mise en forme
- `view` : les vues
- `static` : le CSS, le JS et les images
- `test` : les tests
