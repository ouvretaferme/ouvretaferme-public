<?php
namespace selling;

/**
 * Les gardes d'état d'une campagne, des réglages de vente, d'un client et d'un document PDF qu'aucun test ne
 * tenait : chacune est jugée dans l'état qu'elle refuse et dans celui qu'elle accepte. Une garde qui rendrait
 * toujours TRUE fait rougir sa méthode.
 *
 * En mémoire, sans base : chaque élément se construit ici avec les seules propriétés que sa garde lit.
 *
 * Lancement : dev/test package=selling file=SellingStateGuards
 */
class SellingStateGuardsTest extends \Test {

	public function testCampaignUpdate(): void {

		$this->assertTrue(new Campaign(['status' => Campaign::CONFIRMED])->acceptUpdate(), 'une campagne programmée ne se modifie pas');
		$this->assertFalse(new Campaign(['status' => Campaign::SENT])->acceptUpdate(), 'une campagne envoyée se modifie');

	}

	public function testCampaignDelete(): void {

		$this->assertTrue(new Campaign(['status' => Campaign::CONFIRMED])->acceptDelete(), 'une campagne programmée ne se supprime pas');
		$this->assertFalse(new Campaign(['status' => Campaign::SENT])->acceptDelete(), 'une campagne envoyée se supprime');

	}

	public function testConfigurationUpdateVat(): void {

		$this->assertTrue($this->createConfiguration([])->acceptUpdateVat(), 'une structure légale en France ne règle pas sa TVA');
		$this->assertTrue($this->createConfiguration(['legalCountry' => new \user\Country(['id' => \user\UserSetting::BE])])->acceptUpdateVat(), 'une structure légale en Belgique ne règle pas sa TVA');

		$this->assertFalse($this->createConfiguration(['isLegal' => FALSE])->acceptUpdateVat(), 'une structure sans existence légale règle sa TVA');
		$this->assertFalse($this->createConfiguration(['type' => \structure\Structure::AMAP])->acceptUpdateVat(), 'une AMAP règle sa TVA');
		$this->assertFalse($this->createConfiguration(['legalCountry' => new \user\Country(['id' => \user\UserSetting::GF])])->acceptUpdateVat(), 'une structure d\'un pays sans TVA connue règle sa TVA');
		$this->assertFalse($this->createConfiguration(['legalCountry' => new \user\Country()])->acceptUpdateVat(), 'une structure sans pays règle sa TVA');

	}

	public function testCustomerPurchase(): void {

		$this->assertTrue(new Customer(['id' => 1, 'type' => Customer::PRO])->acceptPurchase(), 'un client professionnel ne vend pas à la structure');

		$this->assertFalse(new Customer(['id' => 1, 'type' => Customer::PRIVATE])->acceptPurchase(), 'un particulier vend à la structure');
		$this->assertFalse(new Customer()->acceptPurchase(), 'un client vide vend à la structure');

	}

	public function testPdfSend(): void {

		$today = \Clock::date().' 08:00:00';
		$yesterday = date('Y-m-d', \Clock::shift('today - 1 day')).' 08:00:00';
		$before = date('Y-m-d', \Clock::shift('today - 2 days')).' 08:00:00';

		foreach([Pdf::DELIVERY_NOTE, Pdf::ORDER_FORM] as $type) {

			$this->assertTrue($this->createPdf($type, $today)->acceptSend(), 'un document '.$type.' du jour ne s\'envoie pas');
			$this->assertTrue($this->createPdf($type, $yesterday)->acceptSend(), 'un document '.$type.' de la veille ne s\'envoie pas');

			$this->assertFalse($this->createPdf($type, $before)->acceptSend(), 'un document '.$type.' de l\'avant-veille s\'envoie');
			$this->assertFalse($this->createPdf($type, $today, $today)->acceptSend(), 'un document '.$type.' déjà envoyé s\'envoie une seconde fois');

		}

		$this->assertFalse($this->createPdf(Pdf::INVOICE, $today)->acceptSend(), 'une facture s\'envoie comme un document de vente');

	}

	private function createConfiguration(array $values): Configuration {

		return new Configuration([
			'structure' => new \structure\Structure($values + [
				'id' => 1,
				'type' => \structure\Structure::PRODUCER,
				'isLegal' => TRUE,
				'legalCountry' => new \user\Country(['id' => \user\UserSetting::FR]),
			]),
		]);

	}

	private function createPdf(string $type, string $createdAt, ?string $emailedAt = NULL): Pdf {

		return new Pdf([
			'type' => $type,
			'createdAt' => $createdAt,
			'emailedAt' => $emailedAt,
		]);

	}

}
