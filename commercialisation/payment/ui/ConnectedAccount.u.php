<?php
namespace payment;

/**
 * L'écran du compte connecté, que seul un prestataire propose : le pendant de ConnectedAccountLib.
 *
 * Le prestataire se déclare en répondant à l'événement `getConnectedAccountUi` par un observateur `ui/Payment.o.php`
 * de son package, qui rend sa classe, fille de ConnectedAccountProviderUi. Une installation en déclare au plus un.
 * Sans déclaration, rien ne s'affiche.
 *
 * Tests : `payment/test/Partner.t.php`.
 */
class ConnectedAccountUi {

	use \Notifiable;

	private static ?array $connectedAccount = NULL;

	/**
	 * @return class-string<ConnectedAccountProviderUi>|NULL
	 */
	public static function getProvider(): ?string {

		return array_first(self::$connectedAccount ??= self::notifyProvider('getConnectedAccountUi', ConnectedAccountProviderUi::class));

	}

	// `$summary` vient de `ConnectedAccountLib::getAdminSummary()`, NULL pour une structure sans connexion
	public static function getAdminUsage(?string $summary): string {

		$provider = self::getProvider();

		return ($provider === NULL or $summary === NULL) ? '' : $provider::getAdminUsage($summary);

	}

}
?>
