#!/bin/bash
#
# Installe l'environnement de test Docker, puis le remet au niveau du code. Se relance sans dégât après
# chaque mise à jour du dépôt : le secret existant est gardé, la base n'est rechargée que si son volume
# est neuf, et data/upgrade, data/schema, structure/fixture comme main/localLogin n'écrivent que ce qui manque.
#
#   bash docker/install.sh
#
# Avec l'archive qu'un propriétaire télécharge de sa structure, l'installation ne contient que cette structure : le
# dump se charge, perd la démonstration, puis reçoit l'archive, et l'administrateur de la structure reçoit un mot
# de passe. Seulement sur une installation neuve ; les relances se font ensuite sans argument.
#
#   bash docker/install.sh --archive <archive.tar.gz>
#
# Variables, toutes facultatives :
#   OTF_PORT            port de la page, sinon le premier libre de 80, 8080 à 8099
#   OTF_SUFFIX          ajouté au nom du projet compose et des conteneurs (ex. -essai), pour faire
#                       tourner une seconde installation à côté d'une première
#   OTF_MYSQL_TIMEOUT   secondes laissées à MySQL pour répondre, 900 par défaut

set -euo pipefail

RACINE=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd -P)
SUFFIXE=${OTF_SUFFIX:-}
PROJET="docker$SUFFIXE"
DELAI=${OTF_MYSQL_TIMEOUT:-900}

export OTF_SUFFIX="$SUFFIXE"

echec() {
	echo "$1" >&2
	exit 1
}

# Le chemin de l'archive se résout avant de changer de dossier : il se donne depuis celui où l'on se trouve.
ARCHIVE=
case "$#:${1:-}" in
	0:)
		;;
	2:--archive)
		ARCHIVE=$2
		DOSSIER_ARCHIVE=$(cd "$(dirname -- "$2")" 2> /dev/null && pwd -P) && ARCHIVE=$DOSSIER_ARCHIVE/$(basename -- "$2")
		;;
	*)
		echec "Usage : bash docker/install.sh, ou bash docker/install.sh --archive <archive.tar.gz> pour une installation qui ne contient que la structure de l'archive."
		;;
esac

cd "$RACINE"

compose() {
	docker compose -f docker/compose.yml "$@"
}

# Compose n'accepte qu'un nom de projet en minuscules, chiffres, - et _
[[ $SUFFIXE =~ ^[a-z0-9_-]*$ ]] || echec "OTF_SUFFIX n'admet que des minuscules, des chiffres, - et _ (par exemple -essai)."
[[ $DELAI =~ ^[0-9]+$ ]] || echec "OTF_MYSQL_TIMEOUT attend un nombre de secondes."

# Commandes à recopier, avec le suffixe en cours quand il est posé, et un autre suffixe pour installer à
# côté : proposer celui en cours retomberait sur les mêmes conteneurs et le même volume.
if [ -n "$SUFFIXE" ]; then
	RAPPEL="OTF_SUFFIX=$SUFFIXE docker compose -f docker/compose.yml"
	RELANCE="OTF_SUFFIX=$SUFFIXE bash docker/install.sh"
	A_COTE="OTF_SUFFIX=${SUFFIXE}2 bash docker/install.sh"
else
	RAPPEL="docker compose -f docker/compose.yml"
	RELANCE="bash docker/install.sh"
	if [ -n "$ARCHIVE" ]; then
		A_COTE="OTF_SUFFIX=-archive bash docker/install.sh"
	else
		A_COTE="OTF_SUFFIX=-essai bash docker/install.sh"
	fi
fi

# Une relance avant le chargement de l'archive la redemande : sans elle, le script poserait la démonstration.
if [ -n "$ARCHIVE" ]; then
	RELANCE="$RELANCE --archive $(printf '%q' "$ARCHIVE")"
fi

# L'archive se lit avant tout conteneur : un fichier absent ou d'une autre nature ne laisse aucune installation
# à moitié faite. Seuls ses deux fichiers SQL sortent, dans un dossier retiré à la sortie du script.
if [ -n "$ARCHIVE" ]; then

	[ -f "$ARCHIVE" ] || echec "L'archive $ARCHIVE n'existe pas. Donner le chemin du fichier .tar.gz téléchargé depuis Ouvretaferme."
	[ -r "$ARCHIVE" ] || echec "L'archive $ARCHIVE ne se lit pas avec les droits de ce compte."

	EXTRAIT=$(mktemp -d)
	trap 'rm -rf "$EXTRAIT"' EXIT

	tar -xzf "$ARCHIVE" -C "$EXTRAIT" commune.sql structure.sql 2> /dev/null \
		|| echec "$ARCHIVE n'est pas une archive de structure de Ouvretaferme : il faut un fichier .tar.gz qui contient commune.sql et structure.sql."

fi

docker compose version > /dev/null 2>&1 || echec "Docker Compose v2 ne répond pas. Les prérequis sont dans INSTALL.md."

# Un conteneur du même nom monté depuis un autre dossier appartient à une autre installation : la
# relancer d'ici remplacerait son code et sa base par ceux de ce dépôt.
DOSSIER=$(docker inspect --type container --format '{{ index .Config.Labels "com.docker.compose.project.working_dir" }}' "mysql-otf$SUFFIXE" 2> /dev/null || true)

# Les deux chemins se comparent résolus : un dépôt ouvert par un lien symbolique reste le même.
if [ -n "$DOSSIER" ]; then
	DOSSIER=$(cd "$DOSSIER" 2> /dev/null && pwd -P || echo "$DOSSIER")
fi

if [ -n "$DOSSIER" ] && [ "$DOSSIER" != "$RACINE/docker" ]; then
	echec "Le conteneur mysql-otf$SUFFIXE appartient à l'installation de $DOSSIER.
Pour installer celle-ci à côté, relancer avec un suffixe : $A_COTE"
fi

# Une archive ne se charge que dans une base neuve : à côté d'autres données, ses identifiants, ceux de la
# production, peuvent heurter les leurs.
if [ -n "$ARCHIVE" ] && { [ -n "$DOSSIER" ] || docker volume inspect "${PROJET}_db" > /dev/null 2>&1; }; then
	echec "L'installation $PROJET a déjà une base, et une archive ne se charge que dans une installation neuve.
Pour installer l'archive à côté : $A_COTE --archive $(printf '%q' "$ARCHIVE")"
fi

port_pris() {
	(exec 3<> "/dev/tcp/127.0.0.1/$1") 2> /dev/null
}

# Une installation qui tourne déjà occupe son propre port
COURANT=$(compose port web-otf 80 2> /dev/null | sed -n 's/.*://p' || true)

if [ -n "${OTF_PORT:-}" ]; then
	PORT=$OTF_PORT
	if [ "$PORT" != "$COURANT" ] && port_pris "$PORT"; then
		echec "Le port $PORT est déjà pris. En choisir un autre par OTF_PORT=<port>, ou laisser le script en trouver un."
	fi
else
	PORT=$COURANT
fi

if [ -z "$PORT" ]; then
	for ESSAI in 80 $(seq 8080 8099); do
		if ! port_pris "$ESSAI"; then
			PORT=$ESSAI
			break
		fi
	done
	[ -n "$PORT" ] || echec "Aucun port libre parmi 80 et 8080 à 8099. En choisir un par OTF_PORT=<port> $RELANCE"
fi

export OTF_PORT="$PORT"

# Un volume de base sans conteneur peut rester d'une autre installation : il serait repris tel quel.
if [ -z "$DOSSIER" ] && docker volume inspect "${PROJET}_db" > /dev/null 2>&1; then
	echec "Le volume ${PROJET}_db existe sans conteneur, peut-être laissé par une autre installation.
S'il est le vôtre, démarrer ses conteneurs par OTF_PORT=$PORT $RAPPEL up -d puis relancer $RELANCE
Sinon, installer à côté avec un suffixe : $A_COTE"
fi

if [ ! -f main/secret.c.php ]; then
	cp main/secret-example.c.php main/secret.c.php
	echo "Configuration locale créée depuis l'exemple : main/secret.c.php"
else
	echo "Configuration locale gardée : main/secret.c.php"
fi

compose up --build -d

# Le serveur temporaire qui charge l'archive n'écoute pas sur le réseau : seul le serveur définitif
# répond en TCP.
echo "Attente de MySQL (chargement de l'archive au premier démarrage, jusqu'à $DELAI s)"
DEBUT=$SECONDS
until compose exec -T mysql-otf mysqladmin ping -h 127.0.0.1 --silent > /dev/null 2>&1; do
	if [ $((SECONDS - DEBUT)) -ge "$DELAI" ]; then
		echec "MySQL ne répond pas après $DELAI s. Lire son journal par $RAPPEL logs mysql-otf
Pour laisser plus de temps au chargement : OTF_MYSQL_TIMEOUT=<secondes> $RELANCE"
	fi
	sleep 5
done

# La paire RSA qui signe les jetons de l'API, hors de git (*.pem) : tirée une fois, jamais réécrite, une paire
# neuve invalidant les jetons déjà remis. php-fpm la lit sous l'utilisateur de son pool, 1000 (docker/php-fpm/www.conf),
# en 0600 comme la bibliothèque OAuth l'accepte.
compose exec -T -w /var/www/otf/framework/api php-fpm-otf sh -s <<'PAIRE' || echec "La paire de clés de l'API (framework/api/private.pem et public.pem) n'a pas pu être posée, voir ci-dessus. La commande $RELANCE la rejoue."
set -e
umask 077
if [ -f private.pem ] && [ -f public.pem ]; then
	echo "Paire de clés de l'API gardée : framework/api/private.pem"
	exit 0
fi
if [ -f public.pem ]; then
	echo "framework/api/public.pem existe sans private.pem, qui ne se reconstruit pas. Supprimer public.pem, puis relancer : les clés d'API déjà émises par cette installation ne s'ouvriront plus." >&2
	exit 1
fi
if [ ! -f private.pem ]; then
	openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:2048 -out private.pem 2> /dev/null
fi
# La publique se déduit de la privée à l'identique : la reconstruire garde valides les jetons déjà signés.
openssl pkey -in private.pem -pubout -out public.pem
chown 1000:1000 private.pem public.pem
echo "Paire de clés de l'API posée : framework/api/private.pem"
PAIRE

# Les clés que l'exemple ne porte pas (chiffrement, signature des ventes, routes des PDF, codes de l'API), tirées
# dans main/secret.c.php à la première installation, et ajoutées à un secret existant qui en manque.
compose exec -T -w /var/www/otf php-fpm-otf php framework/lime.php -e dev main/secret write=1 \
	|| echec "Les clés de la configuration locale n'ont pas pu être posées (main/secret), voir ci-dessus. La commande $RELANCE la rejoue."

# Une installation d'archive se reconnaît à ce témoin, dans le volume de la base dont il suit la vie : « chargement »
# tant que l'archive n'est pas entière en base, puis le nom de la base de la structure.
TEMOIN=/var/lib/mysql/ouvretaferme-archive
INSTALLATION_ARCHIVE=$(compose exec -T mysql-otf cat "$TEMOIN" 2> /dev/null || true)
REPRISE="Pour la reprendre, supprimer l'installation et sa base par $RAPPEL down -v, puis relancer ce script avec --archive."

if [ "$INSTALLATION_ARCHIVE" = "chargement" ]; then
	echec "Le chargement de l'archive s'est arrêté avant la fin, et la base n'en contient qu'une partie. $REPRISE"
fi

if [ -n "$ARCHIVE" ]; then

	echo "Chargement de l'archive $ARCHIVE"

	echo chargement | compose exec -T mysql-otf sh -c "cat > $TEMOIN" \
		|| echec "Le témoin de l'installation n'a pas pu s'écrire dans le volume de la base, voir ci-dessus."

	compose exec -T -w /var/www/otf php-fpm-otf php framework/lime.php -e dev main/localArchive:empty write=1 \
		|| echec "La démonstration n'a pas pu se retirer de la base (main/localArchive:empty), voir ci-dessus. $REPRISE"

	compose exec -T mysql-otf mysql dev_ouvretaferme < "$EXTRAIT/commune.sql" \
		|| echec "commune.sql ne s'est pas chargé, voir l'erreur de MySQL ci-dessus. $REPRISE"

	BASE=$(compose exec -T -w /var/www/otf php-fpm-otf php framework/lime.php -e dev main/localArchive:base) \
		|| { echo "$BASE"; echec "La structure de l'archive ne se lit pas dans la base commune (main/localArchive:base), voir ci-dessus. $REPRISE"; }

	[[ $BASE =~ ^[a-z_]+_[0-9]+$ ]] || echec "main/localArchive:base ne rend pas un nom de base : $BASE"

	compose exec -T mysql-otf mysql -e "CREATE DATABASE \`$BASE\`" \
		|| echec "La base $BASE n'a pas pu se créer, voir l'erreur de MySQL ci-dessus. $REPRISE"

	compose exec -T mysql-otf mysql "$BASE" < "$EXTRAIT/structure.sql" \
		|| echec "structure.sql ne s'est pas chargé, voir l'erreur de MySQL ci-dessus. $REPRISE"

	echo "$BASE" | compose exec -T mysql-otf sh -c "cat > $TEMOIN" \
		|| echec "Le témoin de l'installation n'a pas pu s'écrire dans le volume de la base, voir ci-dessus."

	INSTALLATION_ARCHIVE=$BASE

fi

compose exec -T -w /var/www/otf php-fpm-otf php framework/lime.php -e dev data/upgrade \
	|| echec "La remise à niveau de la base a échoué (data/upgrade), voir ci-dessus. Relancer ce script la rejoue."

# Ce que le code déclare et qu'aucune migration ne pose encore : la colonne d'une contribution, que le décor et les écrans
# lisent aussitôt. OTF_SCHEMA_REMOVE nomme les colonnes qu'on accepte de perdre, `all` pour une base jetable.
compose exec -T -w /var/www/otf php-fpm-otf php framework/lime.php -e dev data/schema write=1 remove="${OTF_SCHEMA_REMOVE:-}" \
	|| echec "Le schéma que déclare le code n'a pas pu se poser (data/schema). Suivre les lignes ci-dessus, où une commande « php … » se lance par « $RAPPEL exec -w /var/www/otf php-fpm-otf php … » et une commande « mysql … » par « $RAPPEL exec mysql-otf mysql … », puis relancer ce script."

# lime écrit ses erreurs sur la sortie standard, que la capture garde : elle se réaffiche avant l'échec.
if [ -n "$INSTALLATION_ARCHIVE" ]; then

	# Le compte de connexion, l'administrateur de la structure de l'archive, sans décor des tests : son mot de passe se
	# tire au premier passage et s'affiche une fois, la relance le garde.
	PAGE_COMPTE=main/localArchive
	COMPTE=$(compose exec -T -w /var/www/otf php-fpm-otf php framework/lime.php -e dev main/localArchive write=1) \
		|| { echo "$COMPTE"; echec "Le compte de connexion n'a pas pu être posé (main/localArchive), voir ci-dessus. Relancer ce script le rejoue."; }

else

	compose exec -T -w /var/www/otf php-fpm-otf php framework/lime.php -e dev structure/fixture write=1 \
		|| echec "La pose du décor des tests a échoué (structure/fixture), voir ci-dessus. Relancer ce script la rejoue."

	# Le compte de connexion, un administrateur de la démonstration : son mot de passe se tire au premier passage et
	# s'affiche une fois, la relance le garde.
	PAGE_COMPTE=main/localLogin
	COMPTE=$(compose exec -T -w /var/www/otf php-fpm-otf php framework/lime.php -e dev main/localLogin write=1) \
		|| { echo "$COMPTE"; echec "Le compte de connexion n'a pas pu être posé (main/localLogin), voir ci-dessus. Relancer ce script le rejoue."; }

fi

if [ "$PORT" = "80" ]; then
	ADRESSE="http://www.dev-ouvretaferme.org"
else
	ADRESSE="http://www.dev-ouvretaferme.org:$PORT"
fi

# Le site ne répond que sous les noms de dev : les adresses qu'il écrit dans ses pages les portent.
echo
echo "Le site répond sur $ADRESSE, et seulement sous ce nom."
echo "Si ce n'est pas déjà fait, ajouter à /etc/hosts :"
echo "127.0.0.1 www.dev-ouvretaferme.org site.dev-ouvretaferme.org api.dev-ouvretaferme.org media.dev-ouvretaferme.org"
echo
echo "Compte de connexion :"
echo "$COMPTE"
echo "Pour tirer un autre mot de passe : $RAPPEL exec -w /var/www/otf php-fpm-otf php framework/lime.php -e dev $PAGE_COMPTE write=1 new=1"
