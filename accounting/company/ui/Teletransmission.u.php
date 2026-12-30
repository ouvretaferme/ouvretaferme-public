<?php
namespace company;

/**
 * Le rendu de la télétransmission aux impôts, que son répondant déclare en répondant à `getTeletransmissionUi` par
 * un observateur `ui/Company.o.php`, une closure par opération de OPERATIONS. Sans répondant, aucun lien n'est
 * donné et aucun message n'est écrit.
 *
 * Le registre est global pour la même raison que celui de TeletransmissionLib.
 */
class TeletransmissionUi {

	use \Notifiable;

	const OPERATIONS = [
		'getDeclarationFailed',
		'urlVatSend',
		'urlTaxReturnSend',
	];

	private static ?array $teletransmission = NULL;

	/**
	 * @return array<string, \Closure> vide sans répondant
	 */
	public static function getTeletransmission(): array {

		return self::$teletransmission ??= self::notifyService('getTeletransmissionUi', self::OPERATIONS);

	}

	/**
	 * Ce qu'un envoi en échec n'a pas encore déposé, d'après `transmissionFailedType`
	 * (`TeletransmissionLib::fillDeclarationTimeline()`).
	 */
	public function getDeclarationFailed(\vat\Declaration $eDeclaration): string {

		$teletransmission = self::getTeletransmission();

		return $teletransmission === [] ? '' : $teletransmission['getDeclarationFailed']($eDeclaration);

	}

	/**
	 * La page d'envoi de la déclaration, NULL sans répondant.
	 */
	public static function urlVatSend(\structure\Structure $eStructure, \vat\Declaration $eDeclaration): ?string {

		$teletransmission = self::getTeletransmission();

		return $teletransmission === [] ? NULL : $teletransmission['urlVatSend']($eStructure, $eDeclaration);

	}

	/**
	 * La page d'envoi de la liasse de l'exercice, NULL sans répondant.
	 */
	public static function urlTaxReturnSend(\structure\Structure $eStructure, \financialYear\FinancialYear $eFinancialYear): ?string {

		$teletransmission = self::getTeletransmission();

		return $teletransmission === [] ? NULL : $teletransmission['urlTaxReturnSend']($eStructure, $eFinancialYear);

	}

}
?>
