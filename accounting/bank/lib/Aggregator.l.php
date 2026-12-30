<?php
namespace bank;

/**
 * Le service qui relie un compte bancaire à sa banque pour en importer les opérations chaque jour.
 *
 * bank ne nomme aucun service : celui de l'installation se déclare en répondant à l'événement
 * `getAggregator` par un observateur `lib/Bank.o.php` de son package, qui rend une closure par
 * opération de OPERATIONS. Une installation déclare au plus un service.
 *
 * Sans service, la banque tient par l'import de relevés : une lecture rend le vide (FALSE ou `[]`),
 * et une écriture lève AggregatorMissingException, sous un code autre que 400. C'est une installation
 * mal câblée, jamais une donnée refusée, et chaque appelant d'une écriture se garde d'abord par
 * `exists()`.
 *
 * Aucune opération ne rend ni ne prend un élément du service : un scalaire, un tableau ou un élément
 * de bank.
 *
 * Le registre ne dépend d'aucune structure : ce sont des déclarations de code, identiques pour tous les
 * tenants, d'où la mémoïsation statique sans index.
 *
 * Tests : `bank/test/Aggregator.t.php`.
 */
class AggregatorLib {

	use \Notifiable;

	const OPERATIONS = [
		'getAspspNames',
		'importForAccount',
	];

	private const RETRY_TIMEOUT = 86400;

	private static ?array $aggregator = NULL;

	/**
	 * @return array<string, \Closure> vide sans service
	 */
	public static function getAggregator(): array {

		return self::$aggregator ??= self::notifyService('getAggregator', self::OPERATIONS);

	}

	public static function exists(): bool {

		return self::getAggregator() !== [];

	}

	/**
	 * Les noms des banques que le service relie dans un pays, par son code ISO. Sans service, aucune.
	 *
	 * @return string[]
	 */
	public static function getAspspNames(string $country): array {

		$aggregator = self::getAggregator();

		return $aggregator === [] ? [] : $aggregator['getAspspNames']($country);

	}

	/**
	 * Réserve la relance d'un compte à l'affichage de ses opérations, une par jour, qu'elle aboutisse ou non : un import
	 * en échec ou sans opération n'en laisse aucune trace, et chaque affichage attendrait la banque. « Actualiser »
	 * reste ouvert.
	 */
	public static function reserveRetry(\structure\Structure $eStructure, BankAccount $eBankAccount): bool {

		return \Cache::redis()->add(self::getRetryKey($eStructure, $eBankAccount), 1, self::RETRY_TIMEOUT);

	}

	public static function getRetryKey(\structure\Structure $eStructure, BankAccount $eBankAccount): string {

		return 'bank-aggregator-retry-'.$eStructure['id'].'-'.$eBankAccount['id'];

	}

	/**
	 * Importe les opérations du compte depuis sa banque.
	 */
	public static function importForAccount(\structure\Structure $eStructure, BankAccount $eBankAccount, bool $automatic): void {

		$aggregator = self::getAggregator();

		if($aggregator === []) {
			throw new AggregatorMissingException('importForAccount');
		}

		$aggregator['importForAccount']($eStructure, $eBankAccount, $automatic);

	}

}

/**
 * Une écriture vers le service bancaire sur une installation qui n'en déclare aucun.
 */
class AggregatorMissingException extends \Exception {

	public function __construct(string $operation) {

		parent::__construct('No bank aggregator declared for \''.$operation.'\'', 500);

	}

}
?>
