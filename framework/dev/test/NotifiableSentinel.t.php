<?php
namespace dev;

/**
 * Une classe qui demande un service ou un prestataire à un autre package ne contrôle pas elle-même la réponse : dans le
 * trait `Notifiable`, `notifyService()` et `notifyProvider()` refusent un second répondant et un contrat mal rempli. Un
 * contrôle recopié garde l'ancienne règle quand celle du trait change, et rien ne le dit.
 *
 * L'inventaire porte sur les classes du produit qui passent la réponse de `self::notify()`, sur place ou par une
 * variable, à une de leurs méthodes qui lève. Une réponse que le trait ne sait pas contrôler se déclare dans `OUTSIDE`.
 *
 * Ce qu'elle ne voit pas : un contrôle écrit dans la méthode qui émet l'événement, ou réponse par réponse dans une
 * boucle, comme `QueueLib::getConsumers()`, celui que porte une autre classe, et une réponse lue sans aucun contrôle.
 *
 * Lancement : dev/test package=dev file=NotifiableSentinel
 */
class NotifiableSentinelTest extends SentinelTest {

	/** Les réponses contrôlées hors du trait, qui n'admet qu'un répondant, `'<fichier>:<événement>' => '<raison>'`. */
	const OUTSIDE = [
		'accounting/cash/lib/Partner.l.php:getCashPartners' => 'chaque prestataire dont un cahier de caisse lit le compte y répond, et sa classe se range sous sa valeur de `Import.partner`',
		'accounting/cash/ui/Partner.u.php:getCashPartnersUi' => 'chaque prestataire dont un cahier de caisse lit le compte y répond, et la classe de ses écrans se range sous sa valeur de `Import.partner`',
		'base/mail/lib/Provider.l.php:getProviders' => 'chaque fournisseur d\'e-mails y répond, et son envoi se range sous sa valeur de `Email.provider`, à côté de l\'envoi par SMTP que la classe ajoute elle-même',
		'commercialisation/payment/lib/Partner.l.php:getPartners' => 'chaque prestataire d\'encaissement y répond, et sa classe se range sous sa valeur de `Link.partner`',
		'commercialisation/payment/ui/Partner.u.php:getPartnersUi' => 'chaque prestataire d\'encaissement y répond, et la classe de ses écrans se range sous sa valeur de `Link.partner`',
		'connector/reading/lib/LanguageModel.l.php:help\getLanguageModels' => 'chaque connecteur y répond par son modèle, qui porte à lui seul toutes les opérations de `CALLS`, pour que l\'un relaie l\'autre',
	];

	public function init(): void {

		foreach($this->getPhpTokens(['Notifiable']) as $file => $tokens) {

			if(str_contains($file, '/test/')) {
				continue;
			}

			foreach(self::findControls($tokens) as $event => $line) {
				$this->addFoundKey('outside', $file, $event, $line);
			}

		}

	}

	public function testAnswersAreCheckedByTheTrait(): void {

		$this->assertDeclared('outside', self::OUTSIDE, 'réponse d\'un événement contrôlée par la classe qui la demande : l\'obtenir par `self::notifyService()` si elle porte des closures, par `self::notifyProvider()` si c\'est une classe, et retirer la méthode de contrôle, ou déclarer l\'événement avec ce que le trait ne sait pas contrôler');

	}

	/** La réponse contrôlée sur place, par une variable ou par l'instance est relevée sous le nom de son événement. */
	public function testDetectorFindsCopiedControls(): void {

		$found = self::findControls(SentinelLib::getTokens(<<<'PHP'
			<?php
			class CarrierLib {
				use \Notifiable;
				public static function getCarrier(): array {
					return self::$carrier ??= self::check(self::notify('getCarrier'));
				}
				public static function getRates(): array {
					$rates = self::notify('shop\\getRates');
					$rates[] = ['pickup' => fn() => 0.0];
					return static::assertRates($rates);
				}
				public function getLabels(): array {
					return $this->check(self::notify('getLabels'));
				}
				private static function check(array $declarations): array {
					if(count($declarations) > 1) {
						throw new \Exception('Declared twice');
					}
					return $declarations;
				}
				private static function assertRates(array $rates): array {
					return array_first($rates) ?? throw new \Exception('No rate');
				}
			}
			PHP));

		$this->assertEquals(['getCarrier' => 5, 'shop\getRates' => 10, 'getLabels' => 13], $found, 'une réponse contrôlée par la classe, sous chacune de ses trois formes');

	}

	/** Les deux méthodes du trait, une fusion qui ne lève pas et un contrôle d'autre chose ne sont pas relevés. */
	public function testDetectorPassesTheTrait(): void {

		$found = self::findControls(SentinelLib::getTokens(<<<'PHP'
			<?php
			class CarrierLib {
				use \Notifiable;
				public static function getCarrier(): array {
					return self::$carrier ??= self::notifyService('getCarrier', self::OPERATIONS);
				}
				public static function getProvider(): ?string {
					return array_first(self::$provider ??= self::notifyProvider('getProvider', CarrierProviderLib::class));
				}
				public static function getZones(): array {
					$zones = self::notify('getZones');
					return self::merge($zones, self::notify('getZonesAbroad'));
				}
				public static function ship(Parcel $eParcel, array $zones): void {
					self::check($eParcel, $zones);
					self::notify('ship', $eParcel);
				}
				private static function merge(array ...$declarations): array {
					return array_merge(...$declarations);
				}
				private static function check(Parcel $eParcel, array $zones): void {
					if(in_array($eParcel['zone'], $zones, TRUE) === FALSE) {
						throw new \Exception('Zone is unknown');
					}
				}
			}
			PHP));

		$this->assertEquals([], $found, 'aucune réponse contrôlée par une classe qui s\'en remet au trait');

	}

	/**
	 * Les événements dont la réponse passe à une méthode de la classe qui lève, avec la ligne de cet appel.
	 *
	 * @return array<string, int>
	 */
	private static function findControls(array $tokens): array {

		$methods = self::getThrowingMethods($tokens);
		$found = [];

		foreach(self::getFunctions($tokens) as [$opening, $closing]) {

			$eventByVariable = [];

			for($i = $opening; $i < $closing; $i++) {

				if($tokens[$i][0] === '=') {
					$eventByVariable[$tokens[$i - 1][1]] = self::getEvent($tokens, $i + 3);
				}

				if(self::isOwnCall($tokens, $i, $methods) === FALSE) {
					continue;
				}

				$end = SentinelLib::getClosing($tokens, $i + 1);

				for($argument = $i + 2; $argument < $end; $argument++) {

					$event = self::getEvent($tokens, $argument) ?? $eventByVariable[$tokens[$argument][1]] ?? NULL;

					if($event !== NULL) {
						$found[$event] = $tokens[$i][2];
					}

				}

			}

		}

		return $found;

	}

	/**
	 * @return string[]
	 */
	private static function getThrowingMethods(array $tokens): array {

		$methods = [];

		foreach(self::getFunctions($tokens) as [$opening, $closing]) {

			if(in_array(T_THROW, array_column(array_slice($tokens, $opening, $closing - $opening), 0), TRUE)) {
				$methods[] = self::getFunctionName($tokens, $opening);
			}

		}

		return $methods;

	}

	/**
	 * L'événement que demande l'appel à `self::notify()` écrit à $position, NULL si rien n'y est demandé. Un nom que porte
	 * une variable se rend tel qu'il est écrit, `$event`.
	 */
	private static function getEvent(array $tokens, int $position): ?string {

		if(self::isOwnCall($tokens, $position, ['notify']) === FALSE) {
			return NULL;
		}

		$event = $tokens[$position + 2];

		return str_replace('\\\\', '\\', self::getString($event) ?? $event[1]);

	}

	/**
	 * Seul compte l'appel qu'une classe adresse à elle-même : le trait confie la réponse à `Package::checkService()`, qui
	 * lève aussi, et c'est le contrôle attendu.
	 */
	private static function isOwnCall(array $tokens, int $position, array $methods): bool {

		return (
			in_array($tokens[$position][1], $methods, TRUE) and
			in_array($tokens[$position - 2][1], ['self', 'static', '$this'], TRUE) and
			$tokens[$position + 1][0] === '('
		);

	}

}
