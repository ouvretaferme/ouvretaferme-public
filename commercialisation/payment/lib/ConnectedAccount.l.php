<?php
namespace payment;

/**
 * Le compte connecté d'une structure, que seul un prestataire propose : il n'entre donc pas dans le contrat commun de
 * PartnerLib.
 *
 * payment ne nomme pas le prestataire : il se déclare en répondant à l'événement `getConnectedAccount` par un
 * observateur `lib/Payment.o.php` de son package, qui rend sa classe, fille de ConnectedAccountProviderLib. Une
 * installation en déclare au plus un.
 *
 * Sans déclaration, aucune structure n'a de compte connecté : les lectures rendent FALSE ou 0, et il n'y a rien à
 * oublier. Une boutique collective n'allume donc pas la carte.
 *
 * Le registre ne dépend d'aucune structure : ce sont des déclarations de code, identiques pour tous les tenants,
 * d'où la mémoïsation statique sans index.
 *
 * Tests : `payment/test/Partner.t.php`.
 */
class ConnectedAccountLib {

	use \Notifiable;

	// Les causes d'une connexion perdue, que la notification `payment-stripe` garde dans son contenu
	const LOST_REFUSED = 'refused';
	const LOST_DEAUTHORIZED = 'deauthorized';

	private static ?array $connectedAccount = NULL;

	/**
	 * @return class-string<ConnectedAccountProviderLib>|NULL
	 */
	public static function getProvider(): ?string {

		return array_first(self::$connectedAccount ??= self::notifyProvider('getConnectedAccount', ConnectedAccountProviderLib::class));

	}

	public static function isConnectedAccount(\structure\Structure $eStructure): bool {

		$provider = self::getProvider();

		return ($provider === NULL) ? FALSE : $provider::isConnectedAccount($eStructure);

	}

	public static function clearCache(): void {

		$provider = self::getProvider();

		if($provider !== NULL) {
			$provider::clearCache();
		}

	}

	// NULL sans déclaration : aucune structure n'a de connexion, et la condition se retire de la requête qui la cite
	public static function getLinkedSql(\Sql $structure): ?\Sql {

		$provider = self::getProvider();

		return ($provider === NULL) ? NULL : $provider::getLinkedSql($structure);

	}

	/**
	 * @return array<int, string>
	 */
	public static function getAdminSummary(\Collection $cStructure): array {

		$provider = self::getProvider();

		return ($provider === NULL or $cStructure->empty()) ? [] : $provider::getAdminSummary($cStructure);

	}

	// NULL sans déclaration : aucune connexion n'est perdue
	public static function getLostStatus(\structure\Structure $eStructure, int $id): ?string {

		$provider = self::getProvider();

		return ($provider === NULL) ? NULL : $provider::getLostStatus($eStructure, $id);

	}

}
?>
