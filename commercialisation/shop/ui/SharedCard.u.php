<?php
namespace shop;

/**
 * Le champ de la carte d'une commande collective, que seul un prestataire sait rendre : le pendant de SharedCardLib.
 *
 * Le prestataire se déclare en répondant à l'événement `getSharedCardUi` par un observateur `ui/Shop.o.php` de son
 * package, qui rend sa classe, fille de SharedCardProviderUi. Une installation en déclare au plus un. Sans
 * déclaration, rien ne s'affiche, et la page de la carte est déjà fermée (`SharedPaymentLib::isCardPayable()`).
 *
 * Tests : `shop/test/SharedCardEmpty.t.php`.
 */
class SharedCardUi {

	use \Notifiable;

	private static ?array $sharedCard = NULL;

	/**
	 * @return class-string<SharedCardProviderUi>|NULL
	 */
	public static function getProvider(): ?string {

		return array_first(self::$sharedCard ??= self::notifyProvider('getSharedCardUi', SharedCardProviderUi::class));

	}

	public static function getForm(array $form, string $content): string {

		$provider = self::getProvider();

		return ($provider === NULL) ? '' : $provider::getForm($form, $content);

	}

}
?>
