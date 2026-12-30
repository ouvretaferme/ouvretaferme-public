<?php
namespace learning;

require_once __DIR__.'/LearningDateFixture.t.php';

/**
 * Une place confirmée qui doit encore son prix le dit dans Mes formations et sur l'accueil, comme sur la page de
 * l'inscription où elle se paie (`DateEnrollmentUi::getPay()`).
 *
 * Décor : les dates de `LearningDateFixtureTest`, dans la transaction du test. Une place qu'une vente a réglée au
 * mauvais prix se joue dans `commercialisation/payment/test/DateEnrollmentPayment.t.php`.
 *
 * Lancement : dev/test package=learning file=DateEnrollmentPay
 */
class DateEnrollmentPayTest extends LearningDateFixtureTest {

	const string TOKEN = 'a0a0a0a0a0a0a0a0a0a0a0a0a0a0a0';

	/**
	 * Le bouton mène à la page qui encaisse, au montant de la place, loin de la date comme la veille.
	 */
	public function testDue(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eUser, $eDateEnrollment] = $this->seedDue();

		// Lus avant que l'horloge avance : `day()` compte depuis elle.
		[$far, $eve] = [$this->day(1).' 10:00:00', $this->day(4).' 10:00:00'];

		foreach($this->getScreens($eUser, $far, ['Mes formations']) as $case => $view) {
			$this->assertEquals(['btn-primary'], $this->getPay($view), $case.', loin de la date');
		}

		foreach($this->getScreens($eUser, $eve) as $case => $view) {
			$this->assertEquals(['btn-primary'], $this->getPay($view), $case.', la veille');
		}

		// L'adresse du lien ouvre la page qui encaisse
		$eCommunity = \structure\CommunityLib::getByStructure($this->eStructureNetwork);

		$this->actAs($eUser);
		$page = $this->renderRoute('reseau/'.$eCommunity['fqn'].'/inscription/'.self::TOKEN);
		$this->actAs($this->eUserAdmin);

		$this->assertTrue(str_contains($page, 'data-ajax="'.DatePublicUi::urlEnrollment($eCommunity, self::TOKEN).'/:doPay"'), 'la page de l\'inscription encaisse');

		// Hors de `build()` : un paiement reçu, que seule la connexion qui encaisse écrit.
		DateEnrollment::model()->update($eDateEnrollment, ['paidAt' => \Clock::datetime()]);

		foreach($this->getScreens($eUser, $eve) as $case => $view) {
			$this->assertEquals([], $this->getPay($view), $case.', la place payée');
		}

	}

	/**
	 * Le jour où une demi-journée se signe, signer reste le seul bouton plein.
	 */
	public function testSigningFirst(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->withSigning(function(): void {

			[$eUser, $eDateEnrollment, $eDate] = $this->seedDue(electronic: TRUE);

			$url = DateSignatureUi::urlSign(\structure\CommunityLib::getByStructure($this->eStructureNetwork), (string)$this->getLine($eDateEnrollment['id'])['signingToken'], DateSignature::getSlotKey($this->day(5), DateSignature::MORNING));

			foreach($this->getScreens($eUser, $this->day(5).' 10:00:00') as $case => $view) {
				$this->assertTrue(str_contains($view, 'href="'.$url.'"'), $case.', la matinée se signe');
				$this->assertEquals(['btn-outline-primary'], $this->getPay($view), $case.', payer vient après');
			}

		});

	}

	/** @return array{0: \user\User, 1: DateEnrollment, 2: Date} Une place confirmée dans cinq jours, au prix de 30 € */
	private function seedDue(bool $electronic = FALSE): array {

		[$eCourse] = $this->seedCourse(quiz: FALSE);
		$eDate = $this->createDate($eCourse, 5);

		if($electronic) {
			$this->switchElectronic($eDate);
		}

		$eUser = $this->createPerson();
		$eDateEnrollment = $this->enrollConfirmed($eDate, $eUser);

		// Hors de `build()` : un prix demande un réseau relié à Stripe, que le décor n'a pas, et l'équipe pose le jeton avec lui.
		DateEnrollment::model()->update($eDateEnrollment, ['price' => 30.0, 'token' => self::TOKEN]);

		return [$eUser, $eDateEnrollment, $eDate];

	}

	/** @return array<string, string> */
	private function getScreens(\user\User $eUser, string $now, array $only = ['Mes formations', 'l\'accueil']): array {

		$this->setClock($now);
		$this->actAs($eUser);

		$screens = [];

		try {

			if(in_array('Mes formations', $only, TRUE)) {
				$screens['Mes formations'] = $this->renderRoute('mes-formations');
			}

			if(in_array('l\'accueil', $only, TRUE)) {
				$cDateEnrollment = DateEnrollmentLib::getNearByUser($eUser);
				$this->assertEquals(1, $cDateEnrollment->count(), 'la place est sur l\'accueil');
				$screens['l\'accueil'] = new DateEnrollmentUi()->getNear($cDateEnrollment);
			}

		} finally {
			$this->actAs($this->eUserAdmin);
		}

		return $screens;

	}

	/** @return string[] La force de chaque bouton qui mène payer la place, à son montant */
	private function getPay(string $view): array {

		$url = DatePublicUi::urlEnrollment(\structure\CommunityLib::getByStructure($this->eStructureNetwork), self::TOKEN);
		$amount = \util\TextUi::money(CommunityLib::getAmountDue(\structure\StructureLib::getById($this->eStructureNetwork['id']), 30.0));

		preg_match_all('#<a href="'.preg_quote($url, '#').'" class="btn ([a-z-]+)">([^<]*)</a>#', $view, $matches);

		return array_values(array_filter($matches[1], fn(int $key) => $matches[2][$key] === s("Payer {value}", $amount), ARRAY_FILTER_USE_KEY));

	}

}
?>
