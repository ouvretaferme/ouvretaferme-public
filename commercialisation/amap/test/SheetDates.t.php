<?php
namespace amap;

/**
 * Une date annulée, passée, ou qu'un producteur ne livre plus, sur la feuille de distribution et sur les deux
 * calendriers qui y mènent. La feuille disait « Aucun producteur ne livre cette distribution » sans nommer celui
 * qui avait annulé, et proposait une place de permanence sur une date passée.
 *
 * Ce qui s'y prouve :
 * 1. la feuille du bureau nomme le producteur qui a annulé ou reporté sa livraison, et rien quand tous livrent ;
 * 2. celle d'une date annulée dit le jour de l'annulation, et non qu'aucun producteur ne la livre ;
 * 3. celle d'une date passée porte son année et n'offre plus de place libre ;
 * 4. sous le calendrier du bureau, la date qu'un producteur ne livre plus est nommée avec lui, et son jour prend la
 *    teinte des dates sans producteur ;
 * 5. le calendrier du producteur marque la date tenue ailleurs qu'au point par défaut de l'AMAP, et la légende la compte.
 *
 * Décor : `BalanceFixtureTest`.
 *
 * Lancement : dev/test package=amap file=SheetDates
 */
class SheetDatesTest extends BalanceFixtureTest {

	/** Points 1 et 4. */
	public function testTheOfficeReadsWhoNoLongerDelivers(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, , , $cDistribution] = $this->scene(5);

		$eProducer = $this->producer($eContract);
		$name = encode($eProducer['producer']['name']);

		$eDistributionCanceled = $this->nth($cDistribution, 2);
		$eDistributionPostponed = $this->nth($cDistribution, 3);
		$eDistributionHeld = $this->nth($cDistribution, 1);

		$this->setHolder($eProducer, $eDistributionCanceled, DistributionHolder::CANCELED);
		$this->setHolder($eProducer, $eDistributionPostponed, DistributionHolder::POSTPONED);

		$this->assertTrue(str_contains($this->sheet($eDistributionCanceled), $name.' ne livre pas'), 'la feuille ne nomme pas le producteur qui a annulé');
		$this->assertTrue(str_contains($this->sheet($eDistributionPostponed), $name.' reporte sa livraison'), 'la feuille ne nomme pas le producteur qui a reporté');

		$held = $this->sheet($eDistributionHeld);

		$this->assertFalse(str_contains($held, 'ne livre pas') or str_contains($held, 'reporte'), 'la feuille d\'une date livrée dit une livraison annulée');

		$html = $this->renderRoute('ferme/'.$eStructureAmap['id'].'/distributions', $data);

		$this->assertEquals([$eDistributionCanceled['id'], $eDistributionPostponed['id']], array_values($data->cDistributionHolderOff->getIds()), 'le calendrier du bureau ne met pas à part les dates que le producteur ne livre plus');
		$this->assertTrue(str_contains($this->flatten($html), 'Livraisons annulées ou reportées à venir'), 'le groupe des livraisons annulées ne se voit pas');

		$this->assertEquals([FALSE, TRUE, TRUE], [
			$this->isWarned($html, $eDistributionHeld),
			$this->isWarned($html, $eDistributionCanceled),
			$this->isWarned($html, $eDistributionPostponed)
		], 'le jour que personne ne livre plus ressemble à un jour livré');

		// Annulée par l'AMAP ensuite, la date n'est plus que parmi les distributions annulées.
		Distribution::model()->update($eDistributionCanceled, ['status' => Distribution::CANCELED]);

		$this->renderRoute('ferme/'.$eStructureAmap['id'].'/distributions', $data);

		$this->assertEquals(
			[[$eDistributionCanceled['id']], [$eDistributionPostponed['id']]],
			[array_values($data->cDistributionCanceled->getIds()), array_values($data->cDistributionHolderOff->getIds())],
			'une distribution annulée se lit aussi parmi les livraisons annulées'
		);

	}

	/** Point 2. */
	public function testACanceledDateSaysWhenItWas(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[, $eContract, , , $cDistribution] = $this->scene(3);

		$eProducer = $this->producer($eContract);
		$eDistribution = $this->nth($cDistribution, 1);

		// Sans build() : l'annulation est éprouvée par `DistributionCancelDeductedTest`, seul compte ici ce que la feuille en dit.
		Distribution::model()->update($eDistribution, ['status' => Distribution::CANCELED, 'canceledAt' => \Clock::datetime()]);

		$sheet = $this->sheet($eDistribution);

		$this->assertTrue(str_contains($sheet, 'Cette distribution a été annulée le '.\util\DateUi::textual(\Clock::date(), \util\DateUi::DATE)), 'la feuille ne dit pas quand la date a été annulée');

		$this->setHolder($eProducer, $eDistribution, DistributionHolder::CANCELED);

		$this->assertFalse(str_contains($this->sheet($eDistribution), 'Aucun producteur ne livre cette distribution'), 'la date annulée dit aussi qu\'aucun producteur ne la livre');

		// Une date annulée avant que l'instant ne soit gardé.
		Distribution::model()->update($eDistribution, ['canceledAt' => NULL]);

		$this->assertTrue(str_contains($this->sheet($eDistribution), 'Cette distribution est annulée.'), 'la date annulée sans jour connu ne se dit plus annulée');

	}

	/** Point 3. */
	public function testAPassedDateCarriesItsYearAndNoFreePlace(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(3);

		$eDistribution = $this->nth($cDistribution, 0);
		$date = $this->getDeliveryDate($eDistribution);
		$eCustomer = $this->customer($eStructureAmap, 'Morgane');
		$this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution);

		$this->connect(self::USER);

		$eConfiguration = ConfigurationLib::readByStructure($eStructureAmap);
		$eConfiguration['features'] = ['duties'];
		ConfigurationLib::update($eConfiguration, ['features']);

		// Sans build() : la pose d'un poste et l'inscription sont éprouvées par `DutyTest`.
		$eDuty = new Duty(['distribution' => $eDistribution, 'name' => 'zzAccueil', 'places' => 2]);
		Duty::model()->insert($eDuty);
		$eVolunteer = new Volunteer(['duty' => $eDuty, 'customer' => $eCustomer]);
		Volunteer::model()->insert($eVolunteer);

		$this->setClock($date.' 12:00:00');

		$sheet = $this->sheet($eDistribution);

		$this->assertTrue(str_contains($sheet, '1 place libre'), 'le jour même, la feuille ne dit plus la place libre');

		$this->setClock(new \DateTimeImmutable($date)->modify('+1 day')->format('Y-m-d').' 12:00:00');

		$sheet = $this->sheet($eDistribution);

		$this->assertTrue(str_contains($sheet, 'Morgane'), 'témoin : la feuille passée ne nomme plus la permanence');
		$this->assertFalse(str_contains($sheet, 'place libre'), 'la feuille passée propose encore une place');
		$this->assertTrue(str_contains($sheet, DistributionUi::getDayTitle($date, TRUE)), 'la feuille passée ne porte pas son année');

		$data = $this->pdfData($eStructureAmap, $eDistribution);
		$pdf = new SheetUi()->getPdf($data->eDistribution, $data->cProducer, $data->eProducer, $data->eProducerSelected);

		// Le récapitulatif, puis la page du producteur.
		$this->assertEquals([2, 2], [
			substr_count($pdf, DistributionUi::getDayTitle($date, FALSE)),
			substr_count($pdf, DistributionUi::getDayTitle($date, TRUE))
		], 'une page imprimée une fois la date passée ne porte pas son année');

	}

	/** Point 5. */
	public function testTheProducerReadsWhereTheDateIsHeld(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, , $ePointDefault, $cDistribution] = $this->scene(3);

		$eProducer = $this->producer($eContract);
		$url = 'ferme/'.$eProducer['producer']['id'].'/amap/'.$eProducer['id'];

		$this->connect($this->userProducer);

		$this->assertFalse(str_contains($this->renderRoute($url), 'util-calendar-sheet-elsewhere'), 'témoin : une date se tient déjà ailleurs');

		$this->connect(self::USER);

		$ePointOther = $this->pointNamed($eStructureAmap, 'zzHalle');
		\shop\Date::model()->update($this->nth($cDistribution, 1)['shopDate'], ['points' => [$ePointOther['id']]]);

		$this->connect($this->userProducer);
		$this->forgetSeed();

		$html = $this->renderRoute($url);

		$this->assertEquals([FALSE, TRUE, FALSE], [
			str_contains($this->dayClass($html, encode(DistributionUi::urlHeldDeck($eProducer, $this->nth($cDistribution, 0)))), 'util-calendar-sheet-elsewhere'),
			str_contains($this->dayClass($html, encode(DistributionUi::urlHeldDeck($eProducer, $this->nth($cDistribution, 1)))), 'util-calendar-sheet-elsewhere'),
			str_contains($this->dayClass($html, encode(DistributionUi::urlHeldDeck($eProducer, $this->nth($cDistribution, 2)))), 'util-calendar-sheet-elsewhere')
		], 'le calendrier du producteur ne marque pas la date tenue ailleurs, et elle seule');
		$this->assertTrue(str_contains($this->flatten($html), $ePointOther['name'].', 1 date'), 'la légende du producteur ne compte pas la date tenue ailleurs');
		$this->assertTrue(str_contains($this->flatten($html), $ePointDefault['name'].', 2 dates'), 'témoin : la légende ne compte pas les deux dates du lieu habituel');

		// Le titre du calendrier compte les livraisons à venir : la légende compte les mêmes, sans celle qu'il a annulée.
		$this->setHolder($eProducer, $this->nth($cDistribution, 2), DistributionHolder::CANCELED);
		$this->forgetSeed();
		$this->assertTrue(str_contains($this->flatten($this->renderRoute($url)), $ePointDefault['name'].', 1 date '), 'la légende compte une livraison annulée');

		// Seule date tenue ailleurs, elle ne se livre plus : ni marque, ni légende.
		$this->setHolder($eProducer, $this->nth($cDistribution, 1), DistributionHolder::CANCELED);
		$this->forgetSeed();
		$this->assertFalse(str_contains($this->renderRoute($url), 'util-calendar-sheet-elsewhere'), 'une livraison annulée garde la marque de son lieu');

	}

	/** Sans la page : l'annulation et le report sont éprouvés par `DistributionHolderCancelTest` et `DistributionHolderPostponeTest`. */
	private function setHolder(Producer $eProducer, Distribution $eDistribution, string $status): void {

		DistributionHolder::model()
			->whereProducer($eProducer)
			->whereDistribution($eDistribution)
			->update(['status' => $status, 'canceledAt' => ($status === DistributionHolder::CANCELED) ? \Clock::datetime() : NULL]);

	}

	/** Le jour de cette date au calendrier du bureau porte-t-il la teinte d'une date sans producteur ? */
	private function isWarned(string $html, Distribution $eDistribution): bool {
		return str_contains($this->dayClass($html, SheetUi::url($eDistribution)), 'util-calendar-sheet-warning');
	}

	/** Les classes du jour qui ouvre cette adresse, et non celles de la légende, qui porte les mêmes marques. */
	private function dayClass(string $html, string $url): string {

		$found = preg_match('/<a [^>]*(?:href|data-ajax)="'.preg_quote($url, '/').'"[^>]*class="util-calendar-sheet-day([^"]*)"/', $html, $matches);

		$this->assertEquals(1, $found, 'témoin : le jour n\'est pas au calendrier, ou n\'ouvre pas sa date');

		return $matches[1] ?? '';

	}

	private function sheet(Distribution $eDistribution): string {

		$this->connect(self::USER);
		$this->forgetSeed();

		return $this->flatten($this->renderRoute(substr(SheetUi::url($eDistribution), 1)));

	}

}
