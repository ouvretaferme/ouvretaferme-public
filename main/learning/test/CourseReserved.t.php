<?php
namespace learning;

require_once __DIR__.'/LearningDateFixture.t.php';

/**
 * L'inscription soumise à abonnement, réglée dans « Prix et financement » (`Course::reserved`, lots
 * G152 et G168) : « Non », « Oui, Pilotage ou Gestion » et « Oui, Pilotage » posent le bit qui leur
 * répond dans `checks` et retirent l'autre, vident le prix abonné quoi que poste son champ, laissent
 * les prix tels quels. Hors du réseau de `LearningSetting::$structureSubscription`, le champ est ignoré.
 *
 * Le réseau du décor tient le rôle du réseau de Ouvretaferme le temps de chaque méthode. Sans le package
 * subscription, comme dans la copie publique du dépôt, aucun réseau n'est désigné : le « Oui » est ignoré
 * comme hors du réseau, et les cas qui posent une réservation s'arrêtent là.
 *
 * Lancement : dev/test package=learning file=CourseReserved
 */
class CourseReservedTest extends LearningDateFixtureTest {

	private ?int $structureSubscriptionInitial;

	public function setUp(): void {

		parent::setUp();

		$this->structureSubscriptionInitial = LearningSetting::$structureSubscription;
		LearningSetting::$structureSubscription = self::COMMUNITY_NETWORK;

	}

	public function tearDown(): void {

		LearningSetting::$structureSubscription = $this->structureSubscriptionInitial;

		parent::tearDown();

	}

	private function updatePrice(Course $eCourse, array $input): array {

		return $this->postParameters($input + [
			'id' => (string)$eCourse['id'],
			'priceFunded' => '',
			'price' => '',
			'fundingNote' => '',
		]);

	}

	/**
	 * Une formation du décor qui pose déjà un critère de comptabilité, que la réservation ne doit pas
	 * toucher.
	 */
	private function seedCourseChecked(): Course {

		[$eCourse] = $this->seedCourse(quiz: FALSE);

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('learning/course:doUpdateChecks', [
			'id' => (string)$eCourse['id'],
			'checks' => [Course::HAS_ACCOUNTING],
		]), 'décor : un critère de comptabilité');

		return $this->getCourse($eCourse['id']);

	}

	/**
	 * Sans le package subscription, le « Oui » du réseau désigné est ignoré comme celui d'un autre réseau.
	 */
	private function assertSubscriptionPackage(Course $eCourse): bool {

		if(\structure\StructureSetting::hasSubscriptionPackage()) {
			return TRUE;
		}

		$this->assertEquals([\ReloadAction::class, NULL], $this->updatePrice($eCourse, ['reserved' => (string)Course::HAS_SUBSCRIPTION, 'paid' => '1', 'price' => '30']), 'sans le package subscription, l\'envoi passe');
		$this->assertEquals(Course::HAS_ACCOUNTING, $this->getCourse($eCourse['id'])['checks']->get(), 'sans le package subscription, aucune réservation n\'est écrite');

		return FALSE;

	}

	/**
	 * Le panneau du réseau désigné montre le champ, sur la valeur de la formation.
	 */
	public function testPanel(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedCourseChecked();

		if($this->assertSubscriptionPackage($eCourse) === FALSE) {
			return;
		}

		$this->executePage('learning/course:updateParameters', ['id' => (string)$eCourse['id']], 'GET', data: $data);
		$this->assertTrue($data->e['acceptSubscriptionCheck'], 'le réseau désigné voit le champ');
		$this->assertEquals(0, $data->e['reserved'], '« Non » sur une formation qui n\'est pas réservée');

		foreach([Course::HAS_SUBSCRIPTION_MANAGEMENT, Course::HAS_SUBSCRIPTION] as $reserved) {

			$this->updatePrice($eCourse, ['reserved' => (string)$reserved, 'paid' => '1', 'price' => '30']);

			$this->executePage('learning/course:updateParameters', ['id' => (string)$eCourse['id']], 'GET', data: $data);
			$this->assertEquals($reserved, $data->e['reserved'], 'la valeur de la formation réservée, '.$reserved);

		}

		LearningSetting::$structureSubscription = NULL;

		$this->executePage('learning/course:updateParameters', ['id' => (string)$eCourse['id']], 'GET', data: $data);
		$this->assertFalse($data->e['acceptSubscriptionCheck'], 'un autre réseau ne voit pas le champ');

	}

	/**
	 * Chaque « Oui » sur une formation payante : son bit est posé à côté des autres critères, l'autre
	 * retiré, les deux prix s'écrivent tels quels, et le prix abonné posté par le champ masqué
	 * s'écrit vide (R4).
	 */
	public function testReserved(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedCourseChecked();

		if($this->assertSubscriptionPackage($eCourse) === FALSE) {
			return;
		}

		$cases = [
			Course::HAS_SUBSCRIPTION_MANAGEMENT => 'Oui, Pilotage ou Gestion',
			Course::HAS_SUBSCRIPTION => 'Oui, Pilotage',
		];

		foreach($cases as $reserved => $label) {

			$this->assertEquals([\ReloadAction::class, NULL], $this->updatePrice($eCourse, ['reserved' => (string)$reserved, 'paid' => '1', 'priceFunded' => '210', 'price' => '30', 'priceSubscribed' => '20']), $label);

			$eCourse = $this->getCourse($eCourse['id']);

			$this->assertEquals($reserved | Course::HAS_ACCOUNTING, $eCourse['checks']->get(), $label.' : son bit est posé, l\'autre retiré, le critère de comptabilité reste');
			$this->assertEquals($reserved, $eCourse->getSubscriptionCheck(), $label.' : la formation est réservée');
			$this->assertEquals([210.0, 30.0], [$eCourse['priceFunded'], $eCourse['price']], $label.' : les deux prix restent');
			$this->assertEquals(NULL, $eCourse['priceSubscribed'], $label.' : le prix abonné s\'écrit vide');

		}

	}

	/**
	 * Une valeur hors des trois, ou un tableau, se refuse, et rien ne s'écrit.
	 */
	public function testReservedInvalid(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedCourseChecked();

		if($this->assertSubscriptionPackage($eCourse) === FALSE) {
			return;
		}

		$this->assertEquals([\FailAction::class, 'Course::reserved.cast'], $this->updatePrice($eCourse, ['reserved' => '1', 'paid' => '1', 'price' => '30']), 'l\'ancienne valeur de la case');
		$this->assertEquals([\FailAction::class, 'Course::reserved.cast'], $this->updatePrice($eCourse, ['reserved' => (string)(Course::HAS_SUBSCRIPTION | Course::HAS_SUBSCRIPTION_MANAGEMENT), 'paid' => '1', 'price' => '30']), 'les deux bits ensemble');
		$this->assertEquals([\FailAction::class, 'Course::reserved.cast'], $this->updatePrice($eCourse, ['reserved' => [(string)Course::HAS_SUBSCRIPTION], 'paid' => '1', 'price' => '30']), 'un tableau forgé');
		$this->assertEquals(Course::HAS_ACCOUNTING, $this->getCourse($eCourse['id'])['checks']->get(), 'rien n\'est écrit');

	}

	/**
	 * Deux bits posés ensemble, par une écriture directe en base, valent Pilotage, le plus strict.
	 */
	public function testBothBits(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedCourseChecked();

		// Sans build() : le panneau ne pose jamais les deux bits, c'est l'écriture directe que le cas éprouve.
		Course::model()->update($eCourse, ['checks' => Course::HAS_SUBSCRIPTION | Course::HAS_SUBSCRIPTION_MANAGEMENT]);

		$eCourse = $this->getCourse($eCourse['id']);

		$this->assertEquals(Course::HAS_SUBSCRIPTION, $eCourse->getSubscriptionCheck(), 'Pilotage');
		$this->assertEquals(CourseUi::getChecksConditions(new \Set(Course::HAS_SUBSCRIPTION)), CourseUi::getChecksConditions($eCourse['checks']), 'la condition dite est celle de Pilotage seul');

	}

	/**
	 * « Qui peut s'inscrire » ne poste pas les bits de l'abonnement, et les garde.
	 */
	public function testChecksKeepReserved(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedCourseChecked();

		if($this->assertSubscriptionPackage($eCourse) === FALSE) {
			return;
		}

		foreach([Course::HAS_SUBSCRIPTION_MANAGEMENT, Course::HAS_SUBSCRIPTION] as $reserved) {

			$this->updatePrice($eCourse, ['reserved' => (string)$reserved, 'paid' => '1', 'price' => '30']);

			$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('learning/course:doUpdateChecks', [
				'id' => (string)$eCourse['id'],
				'checks' => [Course::HAS_VAT],
			]), 'les critères changés');

			$this->assertEquals($reserved | Course::HAS_VAT, $this->getCourse($eCourse['id'])['checks']->get(), 'le bit de l\'abonnement reste, '.$reserved);

		}

	}

	/**
	 * Cochée, « Formation payante » à oui demande toujours au moins un montant, et rien ne s'écrit.
	 */
	public function testReservedWithoutAmount(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedCourseChecked();

		if($this->assertSubscriptionPackage($eCourse) === FALSE) {
			return;
		}

		$this->assertEquals([\FailAction::class, 'Course::price.amount'], $this->updatePrice($eCourse, ['reserved' => (string)Course::HAS_SUBSCRIPTION, 'paid' => '1']), 'oui sans montant');
		$this->assertEquals(Course::HAS_ACCOUNTING, $this->getCourse($eCourse['id'])['checks']->get(), 'la réservation ne s\'écrit pas');

	}

	/**
	 * « Non », ou le champ absent, retire le bit, les autres critères restent, et le prix abonné se
	 * règle de nouveau (R4).
	 */
	public function testUnreserved(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedCourseChecked();

		if($this->assertSubscriptionPackage($eCourse) === FALSE) {
			return;
		}

		foreach([['reserved' => '0'], []] as $posted) {

			$this->updatePrice($eCourse, ['reserved' => (string)Course::HAS_SUBSCRIPTION_MANAGEMENT, 'paid' => '1', 'price' => '30']);
			$this->assertTrue($this->getCourse($eCourse['id'])->hasSubscriptionCheck(), 'décor : réservée');

			$label = ($posted === []) ? 'absent' : '« Non »';

			$this->assertEquals([\ReloadAction::class, NULL], $this->updatePrice($eCourse, $posted + ['paid' => '1', 'price' => '30', 'priceSubscribed' => '20']), $label);

			$eCourse = $this->getCourse($eCourse['id']);

			$this->assertEquals(Course::HAS_ACCOUNTING, $eCourse['checks']->get(), $label.' : le bit se retire, le critère de comptabilité reste');
			$this->assertEquals(20.0, $eCourse['priceSubscribed'], $label.' : le prix abonné s\'écrit');

		}

	}

	/**
	 * Une formation réservée hors du réseau désigné garde sa réservation : le formulaire ne montre pas le
	 * champ, et l'enregistrer pour un autre réglage l'effaçait. Une réservation postée à la main est
	 * ignorée.
	 */
	public function testKeptOutsideNetwork(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedCourseChecked();

		LearningSetting::$structureSubscription = NULL;

		// Hors de `build()`, qui refuserait la réservation à ce réseau : l'état d'un réseau qui n'est plus désigné.
		$checks = Course::HAS_ACCOUNTING | Course::HAS_SUBSCRIPTION;
		Course::model()->update($eCourse, ['checks' => new \Set($checks)]);

		$this->assertEquals([\ReloadAction::class, NULL], $this->postParameters(['id' => (string)$eCourse['id'], 'externalOnly' => '0', 'externalUrl' => '', 'enrollmentEndDays' => '4']), 'la clôture enregistrée');
		$this->assertEquals([4, $checks], [$this->getCourse($eCourse['id'])['enrollmentEndDays'], $this->getCourse($eCourse['id'])['checks']->get()], 'la réservation reste');

		$this->assertEquals([\ReloadAction::class, NULL], $this->updatePrice($eCourse, ['reserved' => (string)Course::HAS_SUBSCRIPTION_MANAGEMENT, 'paid' => '0']), 'une autre réservation postée');
		$this->assertEquals($checks, $this->getCourse($eCourse['id'])['checks']->get(), 'est ignorée');

	}

	/**
	 * Une réservation neuve vide le prix abonné, sur une formation gratuite aussi, dont les montants ne
	 * sont pourtant pas reconstruits. La même réservation enregistrée de nouveau ne le touche pas : une
	 * formation réservée avant cette règle peut encore en porter un.
	 */
	public function testPriceSubscribedKept(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedCourseChecked();

		if($this->assertSubscriptionPackage($eCourse) === FALSE) {
			return;
		}

		$reserved = ['reserved' => (string)Course::HAS_SUBSCRIPTION, 'paid' => '0', 'priceSubscribed' => '0'];

		// Hors de `build()` : l'état d'avant la règle, que le formulaire n'écrit plus.
		Course::model()->update($eCourse, ['priceFunded' => 0.0, 'price' => NULL, 'priceSubscribed' => 0.0]);

		$this->assertEquals([\ReloadAction::class, NULL], $this->updatePrice($eCourse, $reserved), 'gratuite, réservée');

		$eCourseRead = $this->getCourse($eCourse['id']);

		$this->assertTrue($eCourseRead->hasSubscriptionCheck(), 'la réservation est écrite');
		$this->assertEquals([0.0, NULL, NULL], [$eCourseRead['priceFunded'], $eCourseRead['price'], $eCourseRead['priceSubscribed']], 'le prix abonné est vidé, les montants restent');

		Course::model()->update($eCourse, ['price' => 30.0, 'priceSubscribed' => 20.0]);

		// Le champ masqué part avec sa valeur : au-dessus du nouveau prix, elle ne doit pas non plus se refuser.
		foreach([['paid' => '1', 'price' => '30'], ['paid' => '1', 'price' => '10', 'priceSubscribed' => '20']] as $input) {
			$this->assertEquals([\ReloadAction::class, NULL], $this->updatePrice($eCourse, $input + $reserved), 'payante, la même réservation');
			$this->assertEquals([(float)$input['price'], 20.0], [$this->getCourse($eCourse['id'])['price'], $this->getCourse($eCourse['id'])['priceSubscribed']], 'le prix abonné reste');
		}

		$this->assertEquals([\ReloadAction::class, NULL], $this->updatePrice($eCourse, ['reserved' => (string)Course::HAS_SUBSCRIPTION_MANAGEMENT, 'paid' => '1', 'price' => '40'] + $reserved), 'une autre réservation');
		$this->assertEquals(NULL, $this->getCourse($eCourse['id'])['priceSubscribed'], 'vide le prix abonné');

	}

	/**
	 * Hors du réseau désigné, un « Oui » posté par un POST forgé est ignoré, et le prix s'écrit.
	 */
	public function testNetwork(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eCourse = $this->seedCourseChecked();

		LearningSetting::$structureSubscription = NULL;

		$this->assertEquals([\ReloadAction::class, NULL], $this->updatePrice($eCourse, ['reserved' => (string)Course::HAS_SUBSCRIPTION_MANAGEMENT, 'paid' => '1', 'price' => '30']), 'sur un autre réseau');
		$this->assertEquals([Course::HAS_ACCOUNTING, 30.0], [$this->getCourse($eCourse['id'])['checks']->get(), $this->getCourse($eCourse['id'])['price']], 'le prix est écrit, pas la réservation');

		$eCourseOnline = $this->getCourse($this->createCourse($this->eStructureNetwork, Course::PUBLISHED, Course::PRIVATE, type: Course::ONLINE)['id']);

		LearningSetting::$structureSubscription = self::COMMUNITY_NETWORK;

		$this->assertFalse($eCourseOnline->acceptSubscriptionCheck(), 'une formation en ligne du réseau désigné ne la règle pas');
		$this->assertEquals([\ReloadAction::class, NULL], $this->updatePrice($eCourseOnline, ['reserved' => (string)Course::HAS_SUBSCRIPTION, 'paid' => '1', 'price' => '30']), 'l\'envoi passe');
		$this->assertEquals(0, $this->getCourse($eCourseOnline['id'])['checks']->get(), 'sans réservation');

	}

}
?>
