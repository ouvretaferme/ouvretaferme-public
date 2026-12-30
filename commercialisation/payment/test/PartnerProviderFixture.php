<?php
namespace payment;

/**
 * Le prestataire d'encaissement en ligne des tests, fille de PartnerProviderLib : il ne parle à aucun prestataire, et
 * dit reliées et payables les seules structures que le test relie (`link()`), comme un prestataire dont la connexion
 * vit dans une ligne par structure. Un lien de paiement s'y crée sans appel, comme chez un prestataire qui n'ouvre sa
 * page qu'à la visite du client, et rien ne se retire d'un lien qui n'a de page nulle part. Toute autre opération,
 * qui lirait ou écrirait chez le prestataire, lève, pour qu'un test qui en appelle une rougisse avant de rien envoyer.
 *
 * Il se pose par `install()` dans le registre de PartnerLib sous une ou plusieurs valeurs de `Link.partner`, à la place de tous les
 * prestataires déclarés, et vide les registres voisins que remplit un prestataire (interface, compte connecté,
 * remboursement, terminal) : un test qui le pose voit payment comme une installation qui ne déclare que lui, celle
 * de la copie publique. `uninstall()` rend les registres d'avant et oublie les structures reliées.
 *
 * Ce qu'il a refusé reste dans `getRefused()`, que le test relit vide à la fin : un refus attrapé par la page ou par
 * le banc arrêterait une requête à la place de la borne qu'elle éprouve, sans que rien le dise.
 *
 * `$created` joue un geste pendant la création d'un lien, là où un vrai prestataire fait attendre sa réponse : un
 * règlement noté à ce moment ne voit pas encore le lien. Celui d'un abonnement attend la fin de la création, dont il
 * partage le verrou (`LinkLib::create()`). `$deactivated` en joue un pendant le retrait d'un lien, là où un
 * prestataire peut apprendre que la structure l'a quitté. `install()` et `uninstall()` les retirent.
 */
class PartnerProviderFixture extends PartnerProviderLib {

	/** Les registres que le prestataire des tests remplace, classe => propriété : le sien, puis ses voisins vidés. */
	const REGISTRIES = [
		[PartnerLib::class, 'partners'],
		[PartnerUi::class, 'partners'],
		[ConnectedAccountLib::class, 'connectedAccount'],
		[ConnectedAccountUi::class, 'connectedAccount'],
		[OnlineRefundLib::class, 'onlineRefund'],
		[OnlineRefundUi::class, 'onlineRefund'],
		[TerminalLib::class, 'terminal'],
		[TerminalUi::class, 'terminal'],
	];

	/** @var int[] les structures reliées */
	private static array $structures = [];

	/** @var string[] les opérations refusées */
	private static array $refused = [];

	/** Les registres d'avant, dans l'ordre de `REGISTRIES`, NULL quand le prestataire des tests n'est pas posé. */
	private static ?array $registries = NULL;

	/** Le geste joué pendant la création d'un lien, qui reçoit le lien. */
	public static ?\Closure $created = NULL;

	/** Le geste joué pendant le retrait d'un lien, qui reçoit le lien. */
	public static ?\Closure $deactivated = NULL;

	public static function install(string ...$partners): void {

		$registries = [];

		foreach(self::REGISTRIES as $position => [$class, $name]) {

			$property = new \ReflectionProperty($class, $name);

			$registries[] = $property->getValue();
			$property->setValue(NULL, ($position === 0) ? array_fill_keys($partners, self::class) : []);

		}

		self::$registries ??= $registries;
		self::$structures = [];
		self::$refused = [];
		self::$created = NULL;
		self::$deactivated = NULL;

	}

	public static function uninstall(): void {

		if(self::$registries !== NULL) {

			foreach(self::REGISTRIES as $position => [$class, $name]) {
				new \ReflectionProperty($class, $name)->setValue(NULL, self::$registries[$position]);
			}

			self::$registries = NULL;

		}

		self::$structures = [];
		self::$refused = [];
		self::$created = NULL;
		self::$deactivated = NULL;

	}

	/** @return string[] */
	public static function getRefused(): array {
		return self::$refused;
	}

	public static function link(\structure\Structure $eStructure): void {

		self::$structures[] = $eStructure['id'];

	}

	public static function isLinked(\structure\Structure $eStructure): bool {
		return in_array($eStructure['id'], self::$structures, TRUE);
	}

	public static function isPayable(\structure\Structure $eStructure): bool {
		return self::isLinked($eStructure);
	}

	public static function isLinkPayable(\structure\Structure $eStructure): bool {
		return self::isLinked($eStructure);
	}

	public static function acceptWalletOnline(\structure\Structure $eStructure): bool {
		return self::isLinked($eStructure);
	}

	public static function acceptRefunds(\structure\Structure $eStructure): bool {
		return FALSE;
	}

	public static function createLink(Link $eLink, string $name): ?array {

		if(self::$created !== NULL) {
			(self::$created)($eLink);
		}

		return [
			'id' => NULL,
			'url' => \Lime::getUrl().'/paiement/test?id='.$eLink['id'],
		];

	}

	public static function getLinkedIds(\Collection $cStructure): array {
		return array_values(array_intersect($cStructure->getIds(), self::$structures));
	}

	public static function acceptReconnect(\structure\Structure $eStructure): bool {
		return FALSE;
	}

	public static function isRefusal(\Throwable $e): bool {
		return FALSE;
	}

	public static function keepRefusal(\structure\Structure $eStructure, \Closure $run): mixed {
		return $run();
	}

	public static function clearCache(): void {
	}

	public static function deleteByStructure(\structure\Structure $eStructure): void {
		self::refuse('deleteByStructure');
	}

	public static function createSaleCheckout(\selling\Sale $eSale, string $successUrl, string $cancelUrl, int $expiresAt, string $type = 'shop'): array {
		self::refuse('createSaleCheckout');
	}

	public static function expireCheckout(Payment $ePayment): bool {
		self::refuse('expireCheckout');
	}

	public static function closeCheckout(Payment $ePayment): void {
		self::refuse('closeCheckout');
	}

	public static function getCheckoutStatus(Payment $ePayment): ?string {
		self::refuse('getCheckoutStatus');
	}

	// Le lien n'a de page nulle part : rien à retirer
	public static function deactivateLink(Link $eLink): void {

		if(self::$deactivated !== NULL) {
			(self::$deactivated)($eLink);
		}

	}

	// Un réglage du prestataire, qui se lit sans lui parler
	public static function getCardMinimum(): float {
		return PaymentSetting::STRIPE_CARD_AMOUNT_MIN;
	}

	public static function lose(\structure\Structure $eStructure): void {
		self::refuse('lose');
	}

	public static function settleWaiting(\selling\Sale $eSale): bool {
		self::refuse('settleWaiting');
	}

	private static function refuse(string $operation): never {
		self::$refused[] = $operation;
		throw new \LogicException('le prestataire des tests ne parle à personne : '.$operation);
	}

}
?>
