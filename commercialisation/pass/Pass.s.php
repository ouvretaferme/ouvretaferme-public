<?php
namespace pass;

class PassSetting extends \Settings {

	// L'horizon de ce que la console annonce à la structure, en jours : les échéances à venir d'un abonné, et la fin d'un
	// abonnement à dates, qu'elle renouvelle à partir de là (`Pass::isEnding()`)
	const int HORIZON_DAYS = 30;

	// L'onglet « Livraisons » montre sans rien ouvrir les dates jusqu'à la fin du mois où tombe ce nombre de jours : la semaine
	// qui vient s'y lit toujours entière, et chaque mois suivant est dans son pli
	const int DATES_DAYS = 7;

	// Les livraisons d'un geste, toutes dates ensemble (`DeliveryLib::decodeIds()`), au plus : la structure la plus chargée en a
	// 6 900 (mesuré le 2026-12-27)
	const int IDS_MAX = 20000;

	// Les dates d'un geste ou de la synthèse, au plus : une année de livraisons quotidiennes
	const int DATES_MAX = 366;

	// Les livraisons d'une feuille de plusieurs dates, au plus : 1 077 prennent jusqu'à 12 secondes à sortir (mesuré le
	// 2026-12-27), et le serveur coupe une requête trop longue
	const int SHEET_MAX = 2500;

	// Les livraisons livrées d'une date que l'onglet lit pour savoir si l'une repasse à Confirmé, avant de lire toute la date
	const int UNDO_SAMPLE = 10;

	// Les livraisons que « Repasser à Confirmé » nomme une à une : au-delà, elles se comptent par offre
	const int UNDO_NAMED = 10;

	// Les premières livraisons proposées à un nouvel abonné (`OfferLib::getStarts()`) : ce nombre de dates sur une offre sans
	// date de fin et sur une liste de dates, comme sur la page de souscription d'une boutique, et ce nombre de mois au plus
	// sur une offre qui a une date de fin
	const int STARTS_NEXT = 4;
	const int STARTS_MONTHS = 12;

	// Les souscriptions par un lien, sans vente au panier ni paiement qui les retienne, comptées par adresse IP
	const int LINK_WINDOW = 3600;
	const int LINK_LIMIT_IP = 30;

	// Les états que la recherche des abonnés propose : en cours, à renouveler, terminés, résiliés
	const array FILTERS = ['running', 'renew', 'closed', 'canceled'];

	// Ce qui s'y cherche du règlement, à part de l'état : reste dû, à rembourser, débits à confirmer
	const array DUES = ['owed', 'overpaid', 'debits'];

	// Le nom qui s'y cherche se coupe au-delà : chaque ligne de la liste le recopie dans son lien
	const int SEARCH_LENGTH_MAX = 100;

	/**
	 * Les structures que `isActive()` ouvre et que les passes parcourent, toutes à NULL (décidé le 2026-12-28). Une liste ne
	 * sert qu'aux tests : elle borne une passe à la structure du décor, ou ferme le package quand elle est vide.
	 */
	public static ?array $structures = NULL;

	/**
	 * Le package ouvert à une structure. Il garde ce qu'un client a souscrit, l'entrée du menu et la carte de l'écran
	 * Fonctionnalités ; `isProducerActive()` garde les pages du producteur, l'interrupteur de la fonctionnalité et la
	 * souscription en ligne. La fonctionnalité Abonnements et l'offre Gestion s'y ajoutent : elles disent ce que la
	 * structure a choisi (`\structure\Structure::acceptContracts()`), avec le verrou des structures dont la comptabilité ne
	 * prend pas encore en charge un abonnement (`OfferLib::getSaleLock()`). Il ne se lit pas ici : ce qu'un client a
	 * souscrit se sert jusqu'au bout.
	 */
	public static function isActive(\structure\Structure $eStructure): bool {

		return (
			$eStructure->notEmpty() and
			(self::$structures === NULL or in_array($eStructure['id'], self::$structures, TRUE))
		);

	}

	/**
	 * Le package ouvert à une structure qui peut vendre des abonnements : un producteur, qui a une existence légale (décidé le
	 * 2026-12-29). Il garde chaque page du producteur, l'allumage de la fonctionnalité, « Créer un abonnement »
	 * (`Offer::assertCreateFrom()`), et ce qui mène un client à souscrire : la page d'une offre en boutique et son lien. Ce
	 * sont les structures dont l'écran Fonctionnalités montre l'interrupteur (`acceptProduction()`, puis l'existence légale) :
	 * un type ajouté plus tard reste fermé. Le type et l'existence légale se lisent ici et non dans `isActive()`, à qui des
	 * appelants passent une structure dont ils n'ont lu que l'identifiant.
	 */
	public static function isProducerActive(\structure\Structure $eStructure): bool {

		$eStructure->expects(['type', 'isLegal']);

		return (
			self::isActive($eStructure) and
			$eStructure->acceptProduction() and
			$eStructure->isLegal()
		);

	}

	/**
	 * Les structures dont les clients enregistrent une carte pour le débit de leurs échéances, toutes à NULL (décidé le
	 * 2026-12-29). Une carte déjà enregistrée ailleurs se débite et se retire comme avant. Ni le paiement en une fois par
	 * carte en boutique ni un lien de paiement n'en dépendent.
	 */
	public static ?array $cardStructures = [7];

	public static function isCardActive(\structure\Structure $eStructure): bool {

		return (
			self::isActive($eStructure) and
			(self::$cardStructures === NULL or in_array($eStructure['id'], self::$cardStructures, TRUE))
		);

	}

	/**
	 * Fermer les ventes d'abonnements à une comptabilité à l'engagement qui a un cahier actif (`OfferLib::readSaleLock()`,
	 * décidé le 2026-12-29) : une facture dont un règlement a sa ligne au cahier n'y entre plus en entier au journal. FALSE les
	 * rouvre.
	 */
	public static bool $isAccrualRegisterClosed = TRUE;

	/**
	 * Les critères d'une recherche d'abonnés (`PassLib::getSearch()`), sans ceux de `$exclude`, tels que l'adresse les porte. Un
	 * nom « 0 » en est un, que `\Search` tient pour vide.
	 *
	 * @return array<string, mixed>
	 */
	public static function getCriteria(\Search $search, array $exclude = []): array {

		$zero = ($search->get('search') === '0' and in_array('search', $exclude, TRUE) === FALSE) ? ['search' => '0'] : [];

		return $zero + $search->toArray($exclude);

	}

	// Le dernier jour de l'horizon, compté depuis aujourd'hui
	public static function getHorizon(): string {
		return date('Y-m-d', strtotime(\Clock::date().' + '.self::HORIZON_DAYS.' days'));
	}

}
?>
