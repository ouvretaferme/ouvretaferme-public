<?php
namespace invoicing;

/**
 * Le rendu de la plateforme agréée, que son connecteur déclare en répondant à `getPlatformUi` par un
 * observateur `ui/Invoicing.o.php`, une closure par opération de OPERATIONS. Sans plateforme, le nom
 * est générique, aucun lien n'est donné et les blocs d'adresse sont vides.
 *
 * Le registre est global pour la même raison que celui de PlatformLib.
 */
class PlatformUi {

	use \Notifiable;

	const OPERATIONS = [
		'name',
		'url',
		'getAddressForCopy',
		'noAddress',
		'query',
		'getAddressPropertyLabel',
	];

	private static ?array $platform = NULL;

	/**
	 * @return array<string, \Closure> vide sans plateforme
	 */
	public static function getPlatform(): array {

		return self::$platform ??= self::notifyService('getPlatformUi', self::OPERATIONS);

	}

	/**
	 * Le nom de la plateforme, en HTML.
	 */
	public static function name(): string {

		$platform = self::getPlatform();

		return $platform === [] ? s("la plateforme agréée") : $platform['name']();

	}

	/**
	 * L'adresse d'une page du connecteur pour la structure, son accueil quand `$page` est vide, NULL
	 * sans plateforme.
	 */
	public static function url(\structure\Structure $eStructure, string $page = ''): ?string {

		$platform = self::getPlatform();

		return $platform === [] ? NULL : $platform['url']($eStructure, $page);

	}

	/**
	 * L'adresse électronique de `PlatformLib::getDefaultAddress()`, avec son bouton pour la copier.
	 */
	public static function getAddressForCopy(array $address, array $attributes = []): string {

		$platform = self::getPlatform();

		return $platform === [] ? '' : $platform['getAddressForCopy']($address, $attributes);

	}

	/**
	 * Le champ qui choisit une adresse électronique de la structure parmi celles de la plateforme. Sans
	 * plateforme, le champ reste tel que son describer le pose.
	 */
	public static function query(\PropertyDescriber $d): void {

		$platform = self::getPlatform();

		if($platform !== []) {
			$platform['query']($d);
		}

	}

	/**
	 * Le libellé d'une propriété d'une adresse électronique de la plateforme, pour le journal. Sans
	 * plateforme, le nom de la propriété.
	 */
	public static function getAddressPropertyLabel(string $property): string {

		$platform = self::getPlatform();

		return $platform === [] ? $property : $platform['getAddressPropertyLabel']($property);

	}

	/**
	 * Le bloc qui dit à qui gère la comptabilité qu'il n'a pas, ou plus, d'adresse électronique, ou
	 * que celle qu'il a est en erreur.
	 */
	public static function noAddress(?array $address, bool $hadAddress, bool $refused): string {

		$platform = self::getPlatform();

		return $platform === [] ? '' : $platform['noAddress']($address, $hadAddress, $refused);

	}

}
?>
