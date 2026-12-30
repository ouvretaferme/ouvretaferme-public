<?php
namespace shop;

/**
 * La carte d'une commande de boutique collective : une carte saisie une fois, puis une part par producteur, débitées
 * toutes ou libérées toutes. Ce qui écrit les règlements et les ventes reste dans SharedPaymentLib ; ce qui parle au
 * prestataire passe par ici.
 *
 * shop ne nomme pas le prestataire : il se déclare en répondant à l'événement `getSharedCard` par un observateur
 * `lib/Shop.o.php` de son package, qui rend sa classe, fille de SharedCardProviderLib. Une installation en déclare au
 * plus un.
 *
 * Sans déclaration, la carte n'est proposée à aucune boutique, et une commande collective se règle à chaque producteur
 * en direct. Une opération qui suppose une part chez le prestataire lève `payment\PartnerException` sans rien écrire :
 * une part a pu être débitée, et rien ne doit la tenir pour libérée ni en échec.
 *
 * Le registre ne dépend d'aucune structure : ce sont des déclarations de code, identiques pour tous les tenants,
 * d'où la mémoïsation statique sans index.
 *
 * Tests : `shop/test/SharedCardEmpty.t.php`.
 */
class SharedCardLib {

	use \Notifiable;

	// L'issue d'une tentative (`conclude()`)
	const CAPTURED = 'captured';
	const CANCELED = 'canceled';
	const PARTIAL = 'partial';
	const WAITING = 'waiting';

	// L'état d'une part défaite (`unwind()`) : libérée, débitée puis remboursée, débitée et non remboursée, ou illisible
	const PART_RELEASED = 'released';
	const PART_REFUNDED = 'refunded';
	const PART_REFUND_FAILED = 'refundFailed';
	const PART_UNREAD = 'unread';

	// Ce qu'un producteur d'une boutique collective peut recevoir (`getShareStates()`) : sa part, rien faute d'avoir
	// relié un compte, rien tant qu'il n'a pas reconnecté le sien, ou rien tant que le prestataire n'a pas validé son dossier
	const SHARE_LINKED = 'linked';
	const SHARE_UNLINKED = 'unlinked';
	const SHARE_LOST = 'lost';
	const SHARE_PENDING = 'pending';

	private static ?array $sharedCard = NULL;

	/**
	 * @return class-string<SharedCardProviderLib>|NULL
	 */
	public static function getProvider(): ?string {

		return array_first(self::$sharedCard ??= self::notifyProvider('getSharedCard', SharedCardProviderLib::class));

	}

	public static function isOffered(): bool {

		$provider = self::getProvider();

		return ($provider === NULL) ? FALSE : $provider::isOffered();

	}

	public static function getCardMinimum(): float {

		$provider = self::getProvider();

		return ($provider === NULL) ? 0.0 : $provider::getCardMinimum();

	}

	/**
	 * Sans prestataire, aucun producteur ne peut recevoir sa part, et l'écran de la boutique les dit tous à relier.
	 *
	 * @return array<int, string> Une constante SHARE_* par structure, indexée par son id
	 */
	public static function getShareStates(\Collection $cStructure): array {

		$provider = self::getProvider();

		if($provider === NULL) {
			return array_fill_keys($cStructure->getIds(), self::SHARE_UNLINKED);
		}

		return $provider::getShareStates($cStructure);

	}

	/**
	 * Ce que la fermeture d'une tentative attend d'avant sa transaction : les connexions des producteurs au prestataire
	 * et, quand une part existe, leurs bases ouvertes (`SharedPaymentLib::connectDatabases()`), `release()` pouvant
	 * trouver la tentative débitée et signer leurs ventes. Une commande sans part n'ouvre aucune base, sauf pour le
	 * prélèvement (`$isCharge`), qui crée les parts.
	 *
	 * Toute erreur, migration comprise, sort en `SharedCardConnectionException`, pour que chaque geste la refuse sans la
	 * confondre avec les siennes. Une migration qui lève peut laisser sa transaction ouverte : elle est défaite, sans quoi
	 * les commandes suivantes du même processus s'écriraient dans une transaction que rien ne valide. Sous la transaction
	 * d'un appelant, rien n'est défait, la sienne partirait avec.
	 */
	public static function readConnections(\selling\Sale $eSaleShared, bool $isCharge = FALSE): \Collection {

		$provider = self::getProvider();

		if($provider === NULL) {
			return new \Collection();
		}

		$isolated = (\selling\Sale::model()->inTransaction() === FALSE);

		try {

			if(
				$isCharge or
				SharedPaymentLib::getParts($eSaleShared)->notEmpty()
			) {
				SharedPaymentLib::connectDatabases($eSaleShared);
			}

			return $provider::readConnections($eSaleShared);

		} catch(\Throwable $e) {

			if($isolated) {

				// Une connexion perdue annule seule sa transaction, et l'erreur d'origine reste à rendre
				try {
					\ModuleModel::rollBackEverything();
				} catch(\Throwable) {
				}

			}

			throw ($e instanceof SharedCardConnectionException) ? $e : new SharedCardConnectionException($e);

		}

	}

	// Sans prestataire, aucune connexion n'a pu se perdre pendant la transaction
	public static function markLost(\Collection $connections): void {

		$provider = self::getProvider();

		if($provider !== NULL) {
			$provider::markLost($connections);
		}

	}

	public static function isUnlinked(\structure\Structure $eStructure): bool {

		$provider = self::getProvider();

		return ($provider === NULL) ? TRUE : $provider::isUnlinked($eStructure);

	}

	// Sans prestataire, aucun client n'a été laissé chez un producteur
	public static function forgetOrphans(): void {

		$provider = self::getProvider();

		if($provider !== NULL) {
			$provider::forgetOrphans();
		}

	}

	/*
	 * Les opérations qui suivent n'ont de sens que sur une commande que la carte peut payer, ou sur des parts créées
	 * chez le prestataire. Sans lui, un appel vient d'une page restée ouverte ou d'un processus qui garde l'ancienne
	 * déclaration : il refuse avant toute écriture, et les parts gardent leur règlement ouvert.
	 */
	public static function createSetup(\selling\Sale $eSaleShared, \Collection $cSale): string {

		$provider = self::getProvider();

		if($provider === NULL) {
			\payment\PartnerLib::missing('createSetup');
		}

		return $provider::createSetup($eSaleShared, $cSale);

	}

	/**
	 * Prélève la commande avec la carte enregistrée : chaque vente reçoit sa part, réservée sur la carte puis débitée
	 * avec toutes les autres, ou libérée avec elles.
	 *
	 * @return array{url?: string} L'adresse où mener le client, ou la part que la banque veut faire valider, sous les
	 * clés que relit le formulaire du prestataire. Un tableau vide quand un refus est posé par `fail()`.
	 *
	 * `$partsCreated` reçoit les identifiants des parts que cet appel crée, puis NULL dès qu'il peut débiter : après une
	 * erreur, `SharedPaymentLib::isDebitPossible()` les lit.
	 */
	public static function charge(Shop $eShop, Date $eDate, \selling\Sale $eSaleShared, string $setupId, ?array &$partsCreated = []): array {

		$partsCreated = [];

		$provider = self::getProvider();

		if($provider === NULL) {
			\payment\PartnerLib::missing('charge');
		}

		return $provider::charge($eShop, $eDate, $eSaleShared, $setupId, $partsCreated);

	}

	public static function conclude(\Collection $cPayment, bool $close): string {

		$provider = self::getProvider();

		if($provider === NULL) {
			\payment\PartnerLib::missing('conclude');
		}

		return $provider::conclude($cPayment, $close);

	}

	public static function unwind(\Collection $cPayment, bool $final): ?array {

		$provider = self::getProvider();

		if($provider === NULL) {
			\payment\PartnerLib::missing('unwind');
		}

		return $provider::unwind($cPayment, $final);

	}

	public static function getAmountReceived(\payment\Payment $ePayment): float {

		$provider = self::getProvider();

		if($provider === NULL) {
			\payment\PartnerLib::missing('getAmountReceived');
		}

		return $provider::getAmountReceived($ePayment);

	}

}

/**
 * Les bases des producteurs d'une commande collective ne se sont pas ouvertes, ou leurs connexions au prestataire ne se
 * sont pas lues (`SharedCardLib::readConnections()`) : la commande n'est pas écrite, et rien n'est demandé au
 * prestataire.
 *
 * Son message part dans un signal : il nomme la classe de l'erreur et la structure dont la base ne s'ouvre pas, jamais le
 * texte de l'erreur, qui peut citer une donnée du client. `getPrevious()` garde l'erreur entière.
 */
class SharedCardConnectionException extends \Exception {

	public function __construct(\Throwable $previous, \structure\Structure $eStructure = new \structure\Structure()) {

		parent::__construct(get_class($previous).($eStructure->empty() ? '' : ', structure #'.$eStructure['id']), previous: $previous);

	}

}
?>
