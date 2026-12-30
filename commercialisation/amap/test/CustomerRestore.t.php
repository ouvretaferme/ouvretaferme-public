<?php
namespace amap;

require_once __DIR__.'/../../../base/mail/test/RefusedMailFixture.php';

/**
 * Le bureau réintègre un ancien adhérent, et choisit de le prévenir comme à sa sortie.
 *
 * Ce qui s'y prouve :
 * 1. avec une adresse e-mail, « Réintégrer » ouvre le panneau qui demande s'il faut prévenir l'adhérent, oui d'avance,
 *    depuis la liste comme depuis la fiche ; sans adresse, il réintègre sans rien demander ;
 * 2. l'e-mail nomme les souscriptions qui continuent, celle dont les derniers paniers sont à venir avec sa fin, et
 *    celles qui restent arrêtées, une seule ligne par contrat, même après un changement de formule ;
 * 3. personne n'est prévenu sans que le bureau l'ait choisi, ni une seconde fois ;
 * 4. en page entière, le geste mène à l'écran d'origine avec son succès ; rouvert sur un adhérent réintégré, le panneau
 *    y mène aussi.
 *
 * La cotisation abandonnée que le panneau dit s'éprouve dans `CustomerRetireDueTest`.
 *
 * Décor : `SubscriptionFixtureTest`, une saison de vingt semaines. En dev, un e-mail ne s'enregistre que pour une
 * adresse de `MailSetting::$devSendOnly`, et l'envoi au fournisseur est coupé.
 *
 * Lancement : dev/test package=amap file=CustomerRestore
 */
class CustomerRestoreTest extends SubscriptionFixtureTest {

	use \mail\RefusedMailFixture;

	private const string EMAIL = 'zztest.reintegrer.hugo@example.org';
	private const string FOUND = 'HTTP/1.1 302 Found';

	/** @var string[] */
	private array $devSendOnly = [];

	public function setUp(): void {

		parent::setUp();

		$this->devSendOnly = \mail\MailSetting::$devSendOnly;
		\mail\MailSetting::$devSendOnly = [self::EMAIL];
		\util\CurlLib::setLocked(TRUE);

	}

	public function tearDown(): void {

		\util\CurlLib::setLocked(FALSE);
		\mail\MailSetting::$devSendOnly = $this->devSendOnly;

		parent::tearDown();

	}

	public function testTheMemberIsToldWhichContractsContinue(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->expectRefusedMail();
		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(weeks: 20);

		$eCustomer = $this->customer($eStructureAmap, 'Hugo', email: self::EMAIL);

		$engage = function(string $name, ?int $position) use($eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution, $eCustomer): array {

			$this->connect(self::USER);

			$eContractOther = $this->contractOther($eStructureAmap, $eContract, $cDistribution, $eProduct);
			$this->tune($eContractOther, ['name' => $name]);

			$eSubscription = $this->engage($eStructureAmap, $eContractOther, $eCustomer, $eProduct, $ePoint, $cDistribution);

			if($position !== NULL) {
				$this->resign($eSubscription, $this->nth($cDistribution, $position));
			}

			return [$eContractOther, $eSubscription];

		};

		[, $eSubscriptionRunning] = $engage('zz Légumes & fruits', NULL);
		$engage('zz Pain', 1);
		$engage('zz Œufs', 5);
		[$eContractAgain] = $engage('zz Miel', 1);

		// Repris après son arrêt, le contrat continue et ne reste pas arrêté.
		$eSubscriptionAgain = $this->engage($eStructureAmap, $eContractAgain, $eCustomer, $eProduct, $ePoint, $cDistribution);

		$this->setClock($this->getDeliveryDate($this->nth($cDistribution, 3)).' 08:00:00');

		$this->retire($eCustomer, $eSubscriptionRunning, $eSubscriptionAgain);

		$texts = $this->mailsOf(fn() => $this->assertEquals(
			[\ReloadAction::class, 'Customer::restoredCanceled', NULL],
			$this->actionOutcome('amap/customer:doRestore', ['id' => $eCustomer['id'], 'origin' => 'customer', 'notify' => 1]),
			'la réintégration est refusée, ou tait les souscriptions résiliées'
		));

		$this->assertEquals(1, count($texts), 'l\'adhérent réintégré ne reçoit pas un seul e-mail');

		$text = $texts[0] ?? '';

		$this->assertTrue(str_contains($text, 'Depuis le '.\util\DateUi::numeric(\Clock::date()).', vous faites de nouveau partie de l\'AMAP.'), 'l\'e-mail ne dit pas le retour : '.$text);
		$this->assertEquals(
			[1, 1, 1, 1, 1, 1],
			[
				substr_count($text, 'zz Légumes & fruits : votre souscription continue'),
				substr_count($text, 'zz Pain : votre souscription reste arrêtée'),
				substr_count($text, 'zz Œufs : votre souscription continue jusqu\'au '.\util\DateUi::numeric($this->getDeliveryDate($this->nth($cDistribution, 5)))),
				substr_count($text, 'zz Miel : votre souscription continue'),
				substr_count($text, 'reste arrêtée'),
				substr_count($text, 'zz Miel')
			],
			'l\'e-mail ne nomme pas une fois chaque contrat, avec ce qu\'il devient : '.$text
		);

	}

	/** Un changement signé laisse courir l'ancienne formule jusqu'à la première distribution de la nouvelle : l'e-mail ne nomme le contrat qu'une fois. */
	public function testAReplacedFormulaIsNotToldTwice(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->expectRefusedMail();
		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(weeks: 20, privatePrice: 12.5);
		$this->tune($eContract, ['name' => 'zz Miel', 'paymentMode' => Contract::WALLET]);

		$eProductOther = $this->formula($eContract, 10.0);
		$eCustomer = $this->customer($eStructureAmap, 'Agathe', $this->getUser($this->userEmployee), email: self::EMAIL);
		$eSubscription = $this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution);

		$this->setClock($this->getDeliveryDate($this->nth($cDistribution, 1)).' 08:00:00');

		$this->connect($this->userEmployee);
		$this->assertEquals([\RedirectAction::class, NULL], $this->executePage('amap/subscriptionRequest:doCreate', ['subscription' => $eSubscription['id'], 'product' => $eProductOther['id'], 'parts' => '1']), 'témoin : la demande est refusée');

		$eSubscriptionRequest = SubscriptionRequestLib::getWaitingBySubscription($eSubscription);

		$this->connect($this->userProducer);
		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscriptionRequest:doAccept', ['id' => $eSubscriptionRequest['id']]), 'témoin : l\'accord est refusé');

		$eSubscriptionNew = SubscriptionRequestLib::getById($eSubscriptionRequest['id'], ['subscriptionNew'])['subscriptionNew'];

		$this->connect($this->userEmployee);
		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscription:doSign', ['id' => $eSubscriptionNew['id']] + $this->consent()), 'témoin : la signature est refusée');

		$cSubscriptionRunning = SubscriptionLib::getByAmapAndCustomer($eStructureAmap, $eCustomer)->find(fn(Subscription $eSubscriptionRead) => SubscriptionLib::isRunning($eSubscriptionRead));
		$this->assertEquals(2, $cSubscriptionRunning->count(), 'témoin : l\'ancienne formule ne court plus à côté de la nouvelle');

		$this->retire($eCustomer, $eSubscriptionNew);

		$texts = $this->mailsOf(fn() => $this->actionOutcome('amap/customer:doRestore', ['id' => $eCustomer['id'], 'origin' => 'customer', 'notify' => 1]));

		$this->assertEquals([1], array_map(fn(string $text) => substr_count($text, 'zz Miel'), $texts), 'l\'e-mail nomme deux fois un contrat dont la formule a changé : '.implode(' ', $texts));

	}

	public function testNobodyIsToldWithoutTheChoice(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->expectRefusedMail();
		$this->connect(self::USER);

		$eStructureAmap = $this->getStructure($this->amap);
		$eCustomer = $this->customer($eStructureAmap, 'Hugo', email: self::EMAIL);

		foreach([['notify' => 0], []] as $choice) {

			$this->retire($eCustomer);

			$texts = $this->mailsOf(fn() => $this->assertEquals(
				[\ReloadAction::class, 'Customer::restored', NULL],
				$this->actionOutcome('amap/customer:doRestore', ['id' => $eCustomer['id'], 'origin' => 'customer'] + $choice),
				'la réintégration est refusée'
			));

			$this->assertEquals([], $texts, 'l\'adhérent est prévenu sans que le bureau l\'ait choisi : '.json_encode($choice));

		}

		$this->retire($eCustomer);

		$eCustomerFirst = \selling\CustomerLib::getById($eCustomer['id']);
		$eCustomerSecond = \selling\CustomerLib::getById($eCustomer['id']);

		CustomerLib::restore($eStructureAmap, $eCustomerFirst, notify: TRUE);
		CustomerLib::restore($eStructureAmap, $eCustomerSecond, notify: TRUE);

		$this->assertEquals([1, 0], [$eCustomerFirst['notified'], $eCustomerSecond['notified']], 'deux clics préviennent deux fois');

	}

	public function testTheButtonAsksWhomItCanTell(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		$eStructureAmap = $this->getStructure($this->amap);

		$eCustomer = $this->customer($eStructureAmap, 'Hugo', email: self::EMAIL);
		$eCustomerWithout = $this->customer($eStructureAmap, 'Zoé');

		$this->retire($eCustomer);
		$this->retire($eCustomerWithout);

		foreach([
			'list' => fn(\selling\Customer $eCustomerRead) => 'ferme/'.$this->amap.'/adherents?status=inactive',
			'customer' => fn(\selling\Customer $eCustomerRead) => 'adherent/'.$eCustomerRead['id']
		] as $origin => $path) {

			$html = $this->renderRoute($path($eCustomer));

			$this->assertEquals([TRUE, FALSE], [
				str_contains($html, 'href="'.CustomerUi::urlRestore($eCustomer, $origin).'"'),
				str_contains($html, 'doRestore" post-id="'.$eCustomer['id'].'"')
			], $origin.' : « Réintégrer » ne demande pas s\'il faut prévenir l\'adhérent');

			$html = $this->renderRoute($path($eCustomerWithout));

			$this->assertEquals([FALSE, TRUE], [
				str_contains($html, 'href="'.CustomerUi::urlRestore($eCustomerWithout, $origin).'"'),
				str_contains($html, 'doRestore" post-id="'.$eCustomerWithout['id'].'"')
			], $origin.' : « Réintégrer » ouvre une question sans objet, faute d\'adresse');

		}

		$data = $this->viewData('amap/customer:restore', ['id' => $eCustomer['id'], 'origin' => 'list']);
		$panel = new CustomerUi()->restore($data->e, $data->origin, $data->alone)->body;

		$this->assertTrue(str_contains($panel, 'Prévenir '.encode($eCustomer->getName()).' par e-mail'), 'le panneau ne demande pas s\'il faut prévenir l\'adhérent');
		$this->assertEquals(1, preg_match('/<input(?=[^>]*name="notify")(?=[^>]*value="1")(?=[^>]*checked)[^>]*>/', $panel), 'la réponse d\'avance n\'est pas oui');

	}

	public function testTheWholePageLandsOnTheScreenItsOriginNames(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		$eStructureAmap = $this->getStructure($this->amap);
		$eCustomer = $this->customer($eStructureAmap, 'Hugo', email: self::EMAIL);

		$this->retire($eCustomer);

		$origin = fn(array $get, string $requestedWith) => $this->readOrigin('amap/customer:restore', ['id' => $eCustomer['id']] + $get, $requestedWith, fn(\stdClass $data) => $data->origin.' '.($data->alone ? 'seule' : 'par-dessus'));

		$this->assertEquals(
			['customer seule', 'list seule', 'customer seule', 'list par-dessus'],
			[$origin([], 'http'), $origin(['origin' => 'list'], 'http'), $origin(['origin' => 'zz'], 'http'), $origin(['origin' => 'list'], 'ajax')],
			'le panneau ne garde pas l\'écran d\'où il vient'
		);

		$urls = ['customer' => '/adherent/'.$eCustomer['id'], 'list' => '/ferme/'.$this->amap.'/adherents'];

		foreach($urls as $from => $url) {

			$this->assertEquals(
				[\RedirectAction::class, $url.'?success='.urlencode('amap\\Customer::restored'), self::FOUND],
				$this->actionOutcome('amap/customer:doRestore', ['id' => $eCustomer['id'], 'origin' => $from, 'alone' => 1, 'notify' => 0]),
				'en page entière, la réintégration depuis '.$from.' ne mène pas à son écran avec le succès'
			);

			$this->assertEquals(
				[\RedirectAction::class, $url, self::FOUND],
				$this->actionOutcome('amap/customer:restore', ['id' => $eCustomer['id'], 'origin' => $from], 'GET'),
				'rouvert sur un adhérent réintégré, le panneau ne mène pas à son écran'
			);

			$this->retire($eCustomer);

		}

	}

	/** La sortie par la page du bureau, sans prévenir personne, qui garde les souscriptions en cours, à donner toutes. */
	private function retire(\selling\Customer $eCustomer, Subscription ...$running): void {

		$this->connect(self::USER);

		$leave = array_fill_keys(array_map(fn(Subscription $eSubscription) => $eSubscription['id'], $running), CustomerLib::LEAVE_KEEP);

		$this->assertEquals(
			[\ReloadAction::class, NULL],
			$this->executePage('amap/customer:doRetire', ['id' => $eCustomer['id'], 'notify' => 0, 'leave' => $leave]),
			'témoin : la sortie est refusée'
		);

	}

	/** La résiliation par le producteur, à cette dernière distribution. */
	private function resign(Subscription $eSubscription, Distribution $eDistribution): void {

		$this->connect($this->userProducer);

		SubscriptionLib::cancel(SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection()), [
			'endAt' => $this->getDeliveryDate($eDistribution),
			'canceledReason' => 'zzTest résiliation'
		]);

		$this->assertEquals(Subscription::CANCELED, SubscriptionLib::getById($eSubscription['id'], ['status'])['status'], 'témoin : la souscription n\'est pas résiliée');

	}

	/** Le texte des e-mails enregistrés pendant le geste. */
	private function mailsOf(\Closure $gesture): array {

		$last = (int)\mail\Email::model()->select(['id' => new \Sql('MAX(id)', 'int')])->get()['id'];

		$gesture();

		return array_values(\mail\Email::model()
			->select(['text'])
			->where('id', '>', $last)
			->whereTo(self::EMAIL)
			->getCollection()
			->makeArray(fn(\mail\Email $eEmail) => $this->flatten($eEmail['text'])));

	}

}
?>
