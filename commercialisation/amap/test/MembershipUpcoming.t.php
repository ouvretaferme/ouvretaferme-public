<?php
namespace amap;

/**
 * Ce que l'adhérent et le bureau lisent d'un adhérent qui a plusieurs adhésions, ou dont l'adhésion est finie.
 *
 * Bogues tenus :
 * 1. l'onglet Adhésion ne montre que l'adhésion à venir impayée, et l'adhérente ne lit plus la cotisation payée ;
 * 2. avec deux cotisations dues, Mon espace et l'onglet Règlements n'en réclament qu'une ;
 * 3. une adhésion finie la veille se dit encore « Valide » tant que la passe de la nuit n'a pas tourné, et le bloc
 *    de l'onglet Contrats la dit « pas encore enregistrée » ;
 * 4. la page d'adhésion ne dit pas à une adhérente à jour que sa demande ajoute une période, ou le dit à un visiteur ;
 * 5. « Supprimer l'adhésion » annonce la perte du droit de souscrire à qui ne l'a déjà plus, ou le garde.
 *
 * Lancement : dev/test package=amap file=MembershipUpcoming
 */
class MembershipUpcomingTest extends MembershipDueFixtureTest {

	public function testTheTabShowsTheRunningAndTheNextMembership(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructure, $eMembership] = $this->twoYears();

		$this->pay($eMembership);

		$html = $this->space($eStructure, 'membership');

		$this->assertTrue(str_contains($html, s("Adhésion en cours")), 'l\'onglet ne montre pas l\'adhésion qui court');
		$this->assertTrue(str_contains($html, s("Réglée")), 'la cotisation payée ne se lit plus');
		$this->assertTrue(str_contains($html, $this->numeric($this->shift('+300 days'))), 'la fin de l\'adhésion qui court ne se lit pas');
		$this->assertTrue(str_contains($html, s("Adhésion à venir")), 'l\'onglet ne montre pas l\'adhésion qui suit');
		$this->assertTrue(str_contains($html, $this->numeric($this->shift('+665 days'))), 'la période de l\'adhésion qui suit ne se lit pas');
		$this->assertTrue(str_contains($html, \util\TextUi::money(15.0)), 'la cotisation de l\'adhésion qui suit ne se réclame pas');

	}

	public function testBothDueFeesAreClaimed(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructure] = $this->twoYears();

		$this->assertTrue(str_contains($this->space($eStructure, 'home'), \util\TextUi::money(30.0)), 'Mon espace ne réclame pas les deux cotisations');
		$this->assertTrue(str_contains($this->space($eStructure, 'payment'), \util\TextUi::money(30.0)), 'l\'onglet Règlements ne réclame pas les deux cotisations');
		$this->assertEquals(2, substr_count($this->space($eStructure, 'membership'), \util\TextUi::money(15.0)), 'l\'onglet Adhésion ne détaille pas les deux cotisations');

	}

	public function testAnEndedMembershipIsNotValidAnymore(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->settle(['Foyer' => 15.0], ['check']);
		$eMembership = $this->adhere($eStructure, 'Nora', 'Foyer', $this->shift('-30 days'), $this->shift('+9 days'));
		$endAt = $this->shift('+9 days');

		$this->pay($eMembership);
		$this->open($eMembership);

		$valid = MembershipUi::p('status')->values[Membership::VALID];
		$expired = MembershipUi::p('status')->values[Membership::EXPIRED];

		$this->assertEquals($valid, MembershipUi::getStatus($this->read($eMembership)), 'témoin : l\'adhésion qui court ne se dit pas valide');

		$this->setClock($this->shift('+10 days').' 08:00:00');

		$eMembershipEnded = $this->read($eMembership);

		$this->assertEquals(Membership::VALID, $eMembershipEnded['status'], 'témoin : la passe de la nuit a déjà tourné');
		$this->assertEquals($expired, MembershipUi::getStatus($eMembershipEnded), 'une adhésion finie la veille se dit encore valide');

		$data = $this->spaceData($eStructure, 'contract');
		$block = SubscriptionUi::getMembershipMissing($eStructure, $data->eConfiguration);

		$this->assertTrue(str_contains($block, $this->numeric($endAt)), 'le bloc ne dit pas quand l\'adhésion a pris fin');
		$this->assertFalse(str_contains($block, s("Votre adhésion n'est pas encore enregistrée.")), 'une adhésion finie se dit pas encore enregistrée');

	}

	public function testTheRequestPageTellsTheAddedPeriodToItsMemberOnly(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->settle(['Foyer' => 15.0], ['check']);
		$eMembership = $this->adhere($eStructure, 'Nora', 'Foyer', $this->shift('-30 days'), $this->shift('+300 days'));

		$this->open($eMembership);

		$running = s("Votre adhésion court déjà jusqu'au {value}.", $this->numeric($this->shift('+300 days')));

		\user\ConnectionLib::setOnline($this->getUser($this->userEmployee));
		$this->forgetSeed();

		$html = html_entity_decode($this->renderRoute('amap/'.$eStructure['id'].'/adherer'), ENT_QUOTES);

		$this->assertTrue(str_contains($html, $running), 'l\'adhérente ne lit pas que son adhésion court');
		$this->assertTrue(str_contains($html, $this->numeric($this->shift('+301 days'))), 'elle ne lit pas quand commence la période ajoutée');

		// Une seconde adhésion prolonge la première : la fin dite est celle de la dernière, sans trou apparent.
		\user\ConnectionLib::setOnline($this->getUser(self::USER));
		$this->adhereAgain($eStructure, $eMembership, 'Foyer', $this->shift('+301 days'), $this->shift('+665 days'));

		\user\ConnectionLib::setOnline($this->getUser($this->userEmployee));
		$this->forgetSeed();

		$html = html_entity_decode($this->renderRoute('amap/'.$eStructure['id'].'/adherer'), ENT_QUOTES);

		$this->assertTrue(str_contains($html, s("Votre adhésion court déjà jusqu'au {value}.", $this->numeric($this->shift('+665 days')))), 'l\'adhérente lit la fin de sa première adhésion, comme si la suivante n\'existait pas');
		$this->assertTrue(str_contains($html, $this->numeric($this->shift('+666 days'))), 'la période ajoutée ne suit pas la dernière adhésion');

		\user\ConnectionLib::setOnline(new \user\User());
		$this->forgetSeed();

		$html = html_entity_decode($this->renderRoute('amap/'.$eStructure['id'].'/adherer'), ENT_QUOTES);

		$this->assertTrue(str_contains($html, s("Cotisation jusqu'au {value}", $this->numeric(date('Y-m-d', strtotime(\Clock::date().' + 1 year - 1 day'))))), 'témoin : le visiteur ne lit pas la période de sa demande');
		$this->assertFalse(str_contains($html, $this->numeric($this->shift('+665 days'))), 'un visiteur lit la fin de l\'adhésion d\'une autre personne');

	}

	public function testDeletingSaysWhatIsLost(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eMembership, $eMembershipNext] = $this->twoYears();

		$fee = s("Vous annulerez aussi sa cotisation.");
		$contract = s("L'adhérent ne pourra plus souscrire de contrat sans nouvelle adhésion.");

		$said = function(Membership $eMembership) use($fee, $contract): array {

			$html = html_entity_decode(MembershipUi::getDeleteItem($eMembership, $eMembership['customer']), ENT_QUOTES);

			return [str_contains($html, s("Supprimer cette adhésion ?")), str_contains($html, $fee), str_contains($html, $contract)];

		};

		$this->assertEquals([TRUE, TRUE, TRUE], $said($this->read($eMembership)), 'l\'adhésion qui court d\'un adhérent présent');
		$this->assertEquals([TRUE, TRUE, FALSE], $said($this->read($eMembershipNext)), 'une adhésion à venir n\'ouvre encore aucun contrat');

		$eMembershipFree = $this->read($eMembership);
		$eMembershipFree['sale'] = new \selling\Sale();

		$this->assertEquals([TRUE, FALSE, TRUE], $said($eMembershipFree), 'une adhésion sans vente n\'annule aucune cotisation');

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/customer:doRetire', ['id' => $eMembership['customer']['id'], 'notify' => 0]), 'témoin : la sortie est refusée');

		$this->assertEquals([TRUE, TRUE, FALSE], $said($this->read($eMembership)), 'un ancien adhérent ne pouvait déjà plus souscrire');

	}

	/** Nora, son adhésion en cours et celle qui suit, dues toutes les deux, et son compte relié à sa fiche. */
	private function twoYears(): array {

		$eStructure = $this->settle(['Foyer' => 15.0], ['check']);
		$eMembership = $this->adhere($eStructure, 'Nora', 'Foyer', $this->shift('-30 days'), $this->shift('+300 days'));
		$eMembershipNext = $this->adhereAgain($eStructure, $eMembership, 'Foyer', $this->shift('+301 days'), $this->shift('+665 days'));

		$this->open($eMembership);

		return [$eStructure, $eMembership, $eMembershipNext];

	}

	/** La fiche de l'adhérente reliée à son compte. Écrite en direct : le test ne juge pas ce rattachement. */
	private function open(Membership $eMembership): void {

		$eUser = $this->getUser($this->userEmployee);

		$this->inStructure($eMembership['amap'], fn() => \selling\Customer::model()->update($eMembership['customer'], ['user' => $eUser, 'email' => $eUser['email']]));

	}

	private function space(\structure\Structure $eStructure, string $tab): string {

		\user\ConnectionLib::setOnline($this->getUser($this->userEmployee));
		$this->forgetSeed();

		$html = $this->renderRoute(ltrim(HomeUi::urlSpace($eStructure, $tab), '/'));

		\user\ConnectionLib::setOnline($this->getUser(self::USER));

		return html_entity_decode($html, ENT_QUOTES);

	}

	private function spaceData(\structure\Structure $eStructure, string $tab): \stdClass {

		\user\ConnectionLib::setOnline($this->getUser($this->userEmployee));
		$this->forgetSeed();

		$data = new \stdClass();
		$this->executePageAction(ltrim(HomeUi::urlSpace($eStructure, $tab), '/'), [], 'GET', $data);

		\user\ConnectionLib::setOnline($this->getUser(self::USER));

		return $data;

	}

	private function read(Membership $eMembership): Membership {

		$eMembershipRead = MembershipLib::getById($eMembership['id'], Membership::getSelection());

		MembershipLib::fillDue(new \Collection([$eMembershipRead]));

		return $eMembershipRead;

	}

	private function numeric(string $date): string {
		return \util\DateUi::numeric($date, \util\DateUi::DATE);
	}

}
