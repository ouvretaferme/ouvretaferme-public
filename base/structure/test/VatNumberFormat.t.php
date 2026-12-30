<?php
namespace structure;

/**
 * Un numéro de TVA français que la vérification admet doit aussi passer la plateforme agréée, qui refuse
 * la facture électronique dont le vendeur (BT-31) ne suit pas `^FR[0-9A-HJ-NP-Z]{2}[0-9]{9}$` : la clé
 * ne prend ni I ni O, que la saisie confond avec 1 et 0. Elle refuse aussi celle dont l'acheteur (BT-48) porte
 * une clé de deux chiffres qui ne découle pas du SIREN, (12 + 3 × (SIREN mod 97)) mod 97.
 *
 * Lancement : dev/test package=structure file=VatNumberFormat
 */
class VatNumberFormatTest extends \Test {

	private function isRefused(string $vatNumber, string $fail = 'check'): bool {

		$eStructure = new Structure([
			'legalCountry' => new \user\Country(['id' => \user\UserSetting::COUNTRY_FRANCE[0]])
		]);

		$fw = new \FailWatch();

		Structure::checkVatNumber('structure\Configuration', $eStructure, $vatNumber, TRUE);

		return $fw->has('Configuration::vatNumber.'.$fail);

	}

	public function testKeyWithoutIOrO(): void {

		$this->assertFalse($this->isRefused('FR15345678901'), 'clé en chiffres');
		$this->assertFalse($this->isRefused('FRAB345678901'), 'clé en lettres admises');
		$this->assertFalse($this->isRefused('fr 15 345 678 901'), 'espaces et minuscules');

		$this->assertTrue($this->isRefused('FROK345678901'), 'O dans la clé');
		$this->assertTrue($this->isRefused('FR1I345678901'), 'I dans la clé');
		$this->assertTrue($this->isRefused('FR1234567890'), 'un chiffre de moins');

	}

	public function testNumericKeyFollowsSiren(): void {

		$this->assertFalse($this->isRefused('FR32123456789', 'key'), 'clé de l\'exemple du message de forme');
		$this->assertFalse($this->isRefused('FR12000000000', 'key'), 'SIREN multiple de 97, clé 12');
		$this->assertFalse($this->isRefused('FR02000000029', 'key'), 'clé à un chiffre, écrite sur deux');
		$this->assertFalse($this->isRefused('FRAB345678901', 'key'), 'clé à lettre : forme seule');

		$this->assertTrue($this->isRefused('FR33123456789', 'key'), 'clé décalée d\'une unité');
		$this->assertFalse($this->isRefused('FR33123456789'), 'une clé fausse ne se refuse pas comme une forme fausse');
		$this->assertFalse($this->isRefused('FR1234567890', 'key'), 'une forme fausse ne se juge pas sur sa clé');

	}

	/** Un formulaire peut poster une liste là où un texte est attendu : elle se refuse avec un message, sans erreur. */
	public function testListIsRefusedWithAMessage(): void {

		$fw = new \FailWatch();

		$eConfiguration = new Configuration();
		$eConfiguration->build(['vatNumber'], ['vatNumber' => ['FR32123456789']]);

		$this->assertEquals([['Configuration::vatNumber.check', AlertUi::getErrorVatNumber($eConfiguration)]], array_map(fn(array $fail) => [$fail[0], $fail[1]], $fw->format()));
		$this->assertDiffer(AlertUi::getErrorVatNumber('FR'), AlertUi::getErrorVatNumber($eConfiguration), 'le message ne parle pas de la forme');

	}

	/**
	 * La clé se lit aussi hors de la saisie, sur un numéro déjà enregistré : l'envoi d'une facture électronique et
	 * le formulaire qui le montre en erreur. Un numéro d'un autre pays y passe, que sa clé ne suit pas le SIREN.
	 */
	public function testStoredNumberKey(): void {

		$this->assertTrue(Structure::hasWrongVatKey('FR33123456789'), 'clé fausse');
		$this->assertFalse(Structure::hasWrongVatKey('FR32123456789'), 'même SIREN, clé juste');

		$this->assertFalse(Structure::hasWrongVatKey(NULL), 'pas de numéro');
		$this->assertFalse(Structure::hasWrongVatKey('FRAB345678901'), 'clé à lettre');
		$this->assertFalse(Structure::hasWrongVatKey('DE123456789'), 'numéro allemand, deux chiffres après le pays');
		$this->assertFalse(Structure::hasWrongVatKey('BE0123456789'), 'numéro belge');

	}

}
?>
