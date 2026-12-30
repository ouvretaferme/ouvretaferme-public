<?php
namespace pass;

/**
 * La carte qui débite les échéances ne s'enregistre que sur les structures de `PassSetting::$cardStructures`. Hors de cette
 * liste :
 * - rien n'y invite, ni la fiche du producteur, qui ne demande pas non plus de relier Stripe, ni la commande du client, ni
 *   ses e-mails ;
 * - la page de la carte est introuvable, avec ses quatre gestes, et la demande au client est refusée ;
 * - une carte déjà enregistrée se débite encore, et se retire par le client comme par le producteur.
 * Aucune route de l'API ne la lit ni ne l'écrit, pour aucune structure.
 *
 * Sur la liste, la carte garde sa page, sa rangée et son débit. La structure du décor y est posée ou non par chaque cas. Le
 * paiement en une fois par carte et les liens de paiement, qui n'en dépendent pas, sont dans `ShopConfirm` et
 * `LinkCreateSubscription`.
 *
 * Lancement : dev/test package=pass file=CardClosed
 */
class CardClosedTest extends InvoiceRefusedFixtureTest {

	/** La liste du produit, qui ne porte pas la structure du décor. */
	public function testProduct(): void {
		$this->assertEquals([7], new \ReflectionProperty(PassSetting::class, 'cardStructures')->getDefaultValue());
	}

	public function testInvitations(): void {

		$this->runWithCards(function() {

			$ePass = $this->subscribe($this->createOffer(), ['payments' => 3]);

			foreach(['admise' => TRUE, 'hors de la liste' => FALSE] as $case => $isOpen) {

				$this->setCards($isOpen);

				$this->assertEquals(['fiche' => $isOpen, 'commande' => $isOpen, 'page de la carte' => $isOpen, 'e-mail du second refus' => $isOpen], $this->readInvitations($ePass), $case);
				$this->assertEquals($isOpen, $this->hasRecordCard($ePass), $case.' : la rangée « Carte » de la fiche');

				CardProviderFixture::$unlinked = TRUE;

				$this->assertEquals([$isOpen, $isOpen], [$this->hasRecordCard($ePass), str_contains($this->renderRecord($ePass), PassCardUi::getUnlinked($this->eStructure))], $case.', sans connexion qui débite une carte : la rangée et ce qui relie Stripe');

				CardProviderFixture::$unlinked = FALSE;

			}

		});

	}

	public function testGestures(): void {

		$this->runWithCards(function() {

			$ePass = $this->subscribe($this->createOffer(), ['payments' => 3]);
			$request = fn() => $this->describeAction($this->runOpen(fn() => $this->runPage('pass/pass', 'doRequestCard', 'POST', ['id' => (string)$ePass['id']])));

			$this->setCards(FALSE);

			$this->assertEquals('', $this->renderCard($ePass), 'la page');

			foreach([':doCreateSetup' => [], ':doSaveCard' => self::SETUP, ':doStopCard' => []] as $action => $input) {
				$this->assertEquals([\NotExistsAction::class], $this->describeAction($this->postCard($ePass, $action, $input)), $action.' est introuvable');
			}

			$this->assertEquals([\FailAction::class, ['Pass::cardRequested.refused']], $request(), 'la demande au client est refusée');

			$fw = new \FailWatch();
			$this->runOpen(fn() => PassLib::saveCard(PassLib::getById($ePass['id'], Pass::getSelection()), self::SETUP['setupIntent']));

			$this->assertEquals(['Pass::card.refused'], array_column($fw->get(), 1), 'la page déjà passée, la carte est refusée sous le verrou');
			$this->assertEquals([NULL, NULL], array_values(PassLib::getById($ePass['id'])->extracts(['cardExternalId', 'cardConsentAt'])), 'aucune carte n\'est enregistrée');

			$this->setCards(TRUE);

			$this->assertEquals([\ReloadAction::class, 'Pass::cardRequested'], $request(), 'témoin : admise, la demande part');
			$this->assertEquals([\JsonAction::class], $this->describeAction($this->postCard($ePass, ':doCreateSetup')), 'témoin : le formulaire s\'ouvre');
			$this->assertEquals([\ReloadAction::class, 'Pass::cardSaved'], $this->describeAction($this->postCard($ePass, ':doSaveCard', self::SETUP)), 'témoin : la carte s\'enregistre');

		});

	}

	/** Une carte enregistrée avant que la structure sorte de la liste : débitée, montrée et retirée comme sur la liste. */
	public function testSaved(): void {

		$this->runWithCards(function() {

			$now = \Clock::datetime();

			foreach(['admise' => TRUE, 'hors de la liste' => FALSE] as $case => $isOpen) {

				$this->setClock($now);
				$this->setCards(TRUE);

				$ePass = $this->subscribe($this->createOffer(), ['payments' => 3]);
				$dueAt = PaymentLib::getByPass($ePass)->first()['dueAt'];

				// La veille, pour que la carte prenne la première échéance
				$this->setClock(date('Y-m-d', strtotime($dueAt.' - 1 day')).' 18:00:00');
				$this->saveCard($ePass);

				$this->setCards($isOpen);

				$this->assertTrue(str_contains($this->renderCard($ePass), s("Retirer la carte").'</a>'), $case.' : le client lit sa carte et son retrait');
				$this->assertTrue(str_contains($this->renderRecord($ePass), '/pass/pass:doStopCard'), $case.' : le producteur aussi');

				$this->setClock($dueAt.' 07:00:00');
				CardProviderFixture::$outcome = PassCardLib::WAITING;
				$this->runOpen(fn() => PaymentLib::debitCards());

				$this->assertEquals(Payment::PROCESSING, PaymentLib::getByPass($ePass)->first()['card'], $case.' : l\'échéance part en débit');

				CardProviderFixture::$outcome = PassCardLib::PAID;
				$this->setClock($dueAt.' 08:05:00');
				$this->runOpen(fn() => PaymentLib::resumeCards(Payment::PROCESSING));

				$this->assertEquals([\ReloadAction::class, 'Pass::cardStopped'], $this->describeAction($this->postCard($ePass, ':doStopCard')), $case.' : le client la retire');
				$this->assertEquals(NULL, PassLib::getById($ePass['id'])['cardExternalId'], $case.' : retirée chez le prestataire aussi');

				$this->assertTrue($this->renderCard($ePass) !== '', $case.' : la page que le retrait recharge répond');
				$this->assertEquals($isOpen ? [\JsonAction::class] : [\FailAction::class, ['Pass::card.refused']], $this->describeAction($this->postCard($ePass, ':doCreateSetup')), $case.' : une autre carte');
				$this->assertEquals($isOpen, $this->readInvitations($ePass)['page de la carte'], $case.' : le formulaire d\'une autre carte');

			}

		});

	}

	/** La carte reste hors de l'API : l'abonnement n'y est pas une ressource, et aucun contrat ne nomme sa carte ni ses gestes. */
	public function testNotInApi(): void {

		$this->assertEquals([], array_values(array_filter(\dev\ApiDocLib::getExposedModules(), fn(string $module) => str_starts_with($module, 'pass\\'))), 'une ressource de l\'API sort du package des abonnements : elle garde l\'enregistrement d\'une carte par `Pass::acceptCard()` et ne publie pas la carte');

		$named = [];

		foreach(\dev\SentinelLib::getFiles('.a.php', FALSE) as $file => $path) {

			if(preg_match('/card(ExternalId|ConsentAt|StoppedAt)\b|\bPassCardLib\b|\bPassLib::\w*Card\w*\(|\bpass\\\\+Pass::/', file_get_contents($path)) === 1) {
				$named[] = $file;
			}

		}

		$this->assertEquals([], $named, 'un contrat d\'API lit ou écrit la carte d\'un abonnement');

	}

	private function setCards(bool $isOpen): void {
		PassSetting::$cardStructures = $isOpen ? [$this->eStructure['id']] : [];
	}

	private function hasRecordCard(Pass $ePass): bool {
		return array_key_exists(s("Carte"), $this->getRecordItems($this->renderRecord($ePass)));
	}

}
?>
