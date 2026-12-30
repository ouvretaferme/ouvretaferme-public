<?php
namespace pass;

/**
 * Le remboursement d'une facture d'acompte transmise à la plateforme agréée se déclare en encaissement négatif (fr:212)
 * sur la facture d'acompte elle-même, et non sur l'avoir qui le porte :
 *
 * - une seule fois, réparti selon les taux de l'avoir, derrière l'encaissement de l'acompte et jamais sans lui ;
 * - au jour du remboursement quand l'abonnement est résilié, au jour déclaré à l'origine quand le règlement est annulé ;
 * - l'avoir d'un acompte refusé ou rejeté ne se transmet pas.
 *
 * L'offre du décor, à un professionnel : six livraisons d'une courgette à 2,70 € hors taxes (5,5 %) et de deux salades à
 * 4,00 € (20 %), soit 2,8485 € et 9,60 € toutes taxes, vendues 30 € en trois échéances. L'acompte de 10 € se répartit en
 * 10 × 2,8485 / 12,4485 = 2,29 € à 5,5 % et 7,71 € à 20 %.
 *
 * L'envoi d'une facture déclare ses règlements comme `\pdp\InvoiceLib::afterSend()`, que ce package n'appelle pas.
 *
 * Lancement : dev/test package=pass file=DepositRefundCashed
 */
class DepositRefundCashedTest extends RefundCashedFixtureTest {

	const FINAL_STATUS = 'La facture possède déjà un statut final';

	/** Ce que la plateforme répond à la place d'un identifiant, NULL quand elle accepte. */
	private ?string $refusal = NULL;

	/** La plateforme enregistre l'événement, et sa réponse se perd. */
	private bool $lost = FALSE;

	private string $today;

	public function setUp(): void {

		parent::setUp();

		$this->refusal = NULL;
		$this->lost = FALSE;

		$property = new \ReflectionProperty(\invoicing\PlatformLib::class, 'platform');
		$operations = $property->getValue();
		$sendEvent = $operations['sendEvent'];

		$operations['isConnectedPartner'] = fn(int $partner): bool => ($partner === 1);
		$operations['sendEvent'] = function(int $partnerId, string $status, array $options) use($sendEvent): array {

			if($this->refusal !== NULL) {
				return ['id' => NULL, 'message' => $this->refusal, 'httpCode' => 400];
			}

			$answer = $sendEvent($partnerId, $status, $options);

			return $this->lost ? ['id' => NULL, 'message' => NULL, 'httpCode' => 500] : $answer;

		};

		// Les événements de la facture, comme la plateforme les rend
		$operations['getEvents'] = function(int $partnerId): array {

			$events = [];

			foreach($this->sent as $position => $sent) {
				if($sent['partnerId'] === $partnerId) {
					$events[] = ['id' => 990000001 + $position, 'status' => $sent['status'], 'createdAt' => \Clock::datetime(), 'details' => $sent['options']];
				}
			}

			return $events;

		};

		$property->setValue(NULL, $operations);

		// La fiche ne propose de raccorder un compte qu'à une plateforme qui a une adresse
		new \ReflectionProperty(\invoicing\PlatformUi::class, 'platform')->setValue(NULL, ['url' => fn(\structure\Structure $eStructure, string $page): string => '/plateforme-du-test'.$page] + array_fill_keys(\invoicing\PlatformUi::OPERATIONS, fn() => ''));

		$this->today = \Clock::date();

	}

	public function tearDown(): void {

		new \ReflectionProperty(\invoicing\PlatformUi::class, 'platform')->setValue(NULL, NULL);

		parent::tearDown();

	}

	/** Résilié, remboursé trois jours après l'encaissement : un seul négatif, sur l'acompte, au jour du remboursement. */
	public function testTheRefundIsDeclaredOnTheDeposit(): void {

		[$ePass, $eInvoiceDeposit] = $this->subscribeWithDeposit();

		$eInvoicingDeposit = $this->transmit($eInvoiceDeposit);

		$this->assertEquals([[$eInvoicingDeposit['partnerId'], ['5.5' => 2.29, '20' => 7.71], $this->getDay(0)]], $this->getSent(), 'témoin : l\'acompte encaissé');

		$eInvoiceCredit = $this->cancelPass($ePass, $eInvoiceDeposit, $this->getDay(3));
		$eInvoicingCredit = $this->transmit($eInvoiceCredit);

		$this->assertEquals([
			[$eInvoicingDeposit['partnerId'], ['5.5' => 2.29, '20' => 7.71], $this->getDay(0)],
			[$eInvoicingDeposit['partnerId'], ['5.5' => -2.29, '20' => -7.71], $this->getDay(3)],
		], $this->getSent(), 'le négatif, sur l\'acompte, par taux, au jour du remboursement');

		$this->assertEquals(0, $this->countEvents($eInvoicingCredit), 'rien sur l\'avoir');
		$this->assertEquals(990000000 + 2, $this->getRefundPayment($eInvoiceCredit)['partnerId'], 'le remboursement garde l\'identifiant de sa déclaration');

	}

	/** L'avoir fait sans résilier, quatre jours après l'encaissement : aucun argent rendu, le négatif prend le jour d'origine. */
	public function testACanceledPaymentIsWithdrawnOnItsDay(): void {

		[$ePass, $eInvoiceDeposit] = $this->subscribeWithDeposit();

		$eInvoicingDeposit = $this->transmit($eInvoiceDeposit);

		// Un rapprochement bancaire réécrit le jour du règlement après sa déclaration
		\payment\Payment::model()
			->whereId($eInvoiceDeposit['depositPayment'])
			->update(['paidAt' => $this->getDay(2)]);

		$eInvoiceCredit = $this->cancelDepositPayment($ePass, $eInvoiceDeposit, $this->getDay(4));

		$this->assertEquals([$this->getDay(4), $this->getDay(4)], [$eInvoiceCredit['date'], $this->getRefundPayment($eInvoiceCredit)['paidAt']], 'témoin : l\'avoir et son règlement au jour du geste');

		$this->transmit($eInvoiceCredit);

		$this->assertEquals([$eInvoicingDeposit['partnerId'], ['5.5' => -2.29, '20' => -7.71], $this->getDay(0)], $this->getSent()[1] ?? NULL, 'au jour déclaré à l\'origine');

	}

	/** Le règlement annulé avant une résiliation garde le jour d'origine : c'est le geste qui compte, pas l'état de l'abonnement. */
	public function testACanceledPaymentKeepsItsDayAfterThePassIsCanceled(): void {

		[$ePass, $eInvoiceDeposit] = $this->subscribeWithDeposit();

		$this->transmit($eInvoiceDeposit);
		$eInvoiceCredit = $this->cancelDepositPayment($ePass, $eInvoiceDeposit, $this->getDay(4));

		// Le règlement et la résiliation se datent de NOW(), que les deux gestes joués dans la même seconde confondent
		\payment\Payment::model()
			->whereId($this->getRefundPayment($eInvoiceCredit))
			->update(['createdAt' => new \Sql('NOW() - INTERVAL 1 DAY')]);

		$this->assertTrue(PassLib::cancel(new Pass(['id' => $ePass['id'], 'canceledReason' => 'Déménagement', 'cancelEnd' => 0]), $this->getRefund()), 'témoin : résilié ensuite');

		$this->transmit($eInvoiceCredit);

		$this->assertEquals([$this->getDay(0), $this->getDay(0)], array_column($this->getSent(), 2), 'les deux au jour d\'origine');

	}

	/** Un remboursement d'une part de l'acompte : 4 € se répartissent en 4 × 0,229 = 0,92 € à 5,5 % et 3,08 € à 20 %. */
	public function testAPartialRefundDeclaresItsAmount(): void {

		[$ePass, $eInvoiceDeposit] = $this->subscribeWithDeposit();

		$this->transmit($eInvoiceDeposit);
		$eInvoiceCredit = $this->cancelPass($ePass, $eInvoiceDeposit, $this->getDay(3));

		// L'avoir de l'abonnement rend tout l'acompte : la part se pose sur son remboursement
		\payment\Payment::model()
			->whereId($this->getRefundPayment($eInvoiceCredit))
			->update(['amountIncludingVat' => -4.0]);

		$this->transmit($eInvoiceCredit);

		$this->assertEquals(['5.5' => -0.92, '20' => -3.08], $this->getSent()[1][1] ?? NULL, 'la part rendue, par taux');

	}

	/** Une structure non assujettie : un seul montant, au taux nul. */
	public function testWithoutVat(): void {

		$hasVat = $this->eStructure->conf()['hasVat'];

		// Sans build() : il demanderait la date d'effet du changement d'assujettissement, que ce cas n'éprouve pas ; la
		// transaction de la méthode défait l'écriture
		\structure\Configuration::model()->whereStructure($this->eStructure)->update(['hasVat' => FALSE]);
		$this->eStructure->conf()['hasVat'] = FALSE;

		try {

			[$ePass, $eInvoiceDeposit] = $this->subscribeWithDeposit();

			$this->transmit($eInvoiceDeposit);
			$this->transmit($this->cancelPass($ePass, $eInvoiceDeposit, $this->getDay(3)));

			$this->assertEquals([['0' => 10.0], ['0' => -10.0]], array_column($this->getSent(), 1), 'l\'acompte, puis son remboursement');

		} finally {
			$this->eStructure->conf()['hasVat'] = $hasVat;
		}

	}

	/** Biens ou services, avec ou sans option pour les débits : le négatif suit toujours le positif. */
	public function testEveryKindOfDepositIsDeclared(): void {

		foreach([
			[\selling\Invoice::GOOD, FALSE],
			[\selling\Invoice::SERVICE, FALSE],
			[\selling\Invoice::SERVICE, TRUE],
			[\selling\Invoice::MIXED, FALSE],
		] as [$nature, $debits]) {

			$this->sent = [];

			[$ePass, $eInvoiceDeposit] = $this->subscribeWithDeposit();

			\selling\Invoice::model()->update($eInvoiceDeposit, ['nature' => $nature, 'mentionDebitsOption' => $debits]);

			$this->transmit($eInvoiceDeposit);
			$eInvoiceCredit = $this->cancelPass($ePass, $eInvoiceDeposit, $this->getDay(3));

			\selling\Invoice::model()->update($eInvoiceCredit, ['nature' => $nature, 'mentionDebitsOption' => $debits]);

			$this->transmit($eInvoiceCredit);

			$this->assertEquals([['5.5' => 2.29, '20' => 7.71], ['5.5' => -2.29, '20' => -7.71]], array_column($this->getSent(), 1), $nature.($debits ? ', débits' : ''));

		}

	}

	/** L'acompte transmis après son avoir : rien d'abord, puis l'encaissement à son jour et le remboursement au sien. */
	public function testADepositTransmittedAfterItsCreditNote(): void {

		[$ePass, $eInvoiceDeposit] = $this->subscribeWithDeposit();
		$eInvoiceCredit = $this->cancelPass($ePass, $eInvoiceDeposit, $this->getDay(3));

		$eInvoicingCredit = $this->transmit($eInvoiceCredit);

		$this->assertEquals([[], 0], [$this->getSent(), $this->countEvents($eInvoicingCredit)], 'l\'acompte n\'est pas transmis : rien ne part ni n\'attend');

		$eInvoicingDeposit = $this->transmit($eInvoiceDeposit);

		$this->assertEquals([
			[$eInvoicingDeposit['partnerId'], ['5.5' => 2.29, '20' => 7.71], $this->getDay(0)],
			[$eInvoicingDeposit['partnerId'], ['5.5' => -2.29, '20' => -7.71], $this->getDay(3)],
		], $this->getSent(), 'l\'encaissement, puis le remboursement');

	}

	/** Un acompte refusé, non lu ou d'une autre connexion : rien ne part, sur aucun des deux, et l'envoi de l'avoir ne lève pas. */
	public function testNothingLeavesOnADepositThatRefusesCash(): void {

		foreach([
			'refusé' => ['pdpStatus' => \invoicing\InvoicingSetting::STATUS_REFUSED],
			'rejeté' => ['pdpStatus' => \invoicing\InvoicingSetting::STATUS_REJECTED_BY_PLATFORM],
			'non lu' => ['status' => \invoicing\Invoicing::ERROR],
			'd\'une autre connexion' => ['partner' => 2],
		] as $case => $values) {

			$this->sent = [];

			[$ePass, $eInvoiceDeposit] = $this->subscribeWithDeposit();

			$eInvoicingDeposit = $this->transmit($eInvoiceDeposit);
			$eInvoiceCredit = $this->cancelPass($ePass, $eInvoiceDeposit, $this->getDay(3));

			\invoicing\Invoicing::model()->update($eInvoicingDeposit, $values);

			$eInvoicingCredit = $this->transmit($eInvoiceCredit);

			$this->assertEquals([1, 1, 0], [count($this->sent), $this->countEvents($eInvoicingDeposit), $this->countEvents($eInvoicingCredit)], 'acompte '.$case.' : son seul encaissement');

		}

	}

	/** Un acompte transmis dont l'encaissement n'a jamais été demandé : pas de négatif seul, sur aucun des deux. */
	public function testNothingLeavesWithoutTheDepositCash(): void {

		[$ePass, $eInvoiceDeposit] = $this->subscribeWithDeposit();

		$eInvoicingDeposit = $this->send($eInvoiceDeposit);
		$eInvoiceCredit = $this->cancelPass($ePass, $eInvoiceDeposit, $this->getDay(3));
		$eInvoicingCredit = $this->transmit($eInvoiceCredit);

		$this->assertEquals([[], 0, 0], [$this->getSent(), $this->countEvents($eInvoicingDeposit), $this->countEvents($eInvoicingCredit)], 'rien');

	}

	/** L'encaissement en file : le remboursement l'attend, sans tentative comptée, et part après lui. */
	public function testTheRefundWaitsForAQueuedCash(): void {

		[$ePass, $eInvoiceDeposit] = $this->subscribeWithDeposit();

		$this->refusal = 'La facture liée est en cours de traitement';
		$eInvoicingDeposit = $this->transmit($eInvoiceDeposit);
		$this->refusal = NULL;

		$eInvoiceCredit = $this->cancelPass($ePass, $eInvoiceDeposit, $this->getDay(3));
		$this->transmit($eInvoiceCredit);

		$this->assertEquals([], $this->getSent(), 'le remboursement ne part pas avant l\'encaissement');
		$this->assertEquals([
			[\invoicing\OutgoingEvent::FAILED, 1],
			[\invoicing\OutgoingEvent::WAITING, 0],
		], $this->getStates($eInvoicingDeposit), 'il attend sur l\'acompte');

		$retrying = \invoicing\OutgoingEventLib::getRetrying($this->eStructure);

		$this->assertEquals([1, 1], [$retrying['cashed'] ?? NULL, $retrying['canceled'] ?? NULL], 'la liste des ventes compte l\'encaissement et le remboursement qu\'il retient');

		foreach(['2027-08-31' => FALSE, '2027-09-01' => TRUE] as $date => $hasDeadline) {

			// Sans Lib : la date que la plateforme rend avec la facture, qu'aucun geste du produit ne change
			\invoicing\Invoicing::model()->update($eInvoicingDeposit, ['date' => $date]);

			$this->assertEquals($hasDeadline, \invoicing\OutgoingEventLib::getRetrying($this->eStructure)['deadline'] !== NULL, 'une date limite pour un acompte du '.$date);

		}

		$this->retry(2);

		$this->assertEquals([
			[$eInvoicingDeposit['partnerId'], ['5.5' => 2.29, '20' => 7.71], $this->getDay(0)],
			[$eInvoicingDeposit['partnerId'], ['5.5' => -2.29, '20' => -7.71], $this->getDay(3)],
		], $this->getSent(), 'l\'encaissement d\'abord, puis le remboursement, chacun à son jour');

	}

	/** Le remboursement attend l'encaissement, et non la connexion : quand elle revient, il l'attend encore. */
	public function testTheRefundStillWaitsForTheCashOnceReconnected(): void {

		[$ePass, $eInvoiceDeposit] = $this->subscribeWithDeposit();

		$this->refusal = 'Montant refusé';
		$eInvoicingDeposit = $this->transmit($eInvoiceDeposit);
		$this->transmit($this->cancelPass($ePass, $eInvoiceDeposit, $this->getDay(3)));
		$this->refusal = NULL;

		$this->isExpired = TRUE;
		$this->runQueue();
		$this->isExpired = FALSE;

		$getReasons = fn(): array => \invoicing\OutgoingEvent::model()
			->select(['id', 'lastError'])
			->whereInvoicing($eInvoicingDeposit)
			->sort(['id' => SORT_ASC])
			->getCollection()
			->makeArray(fn(\invoicing\OutgoingEvent $eOutgoingEvent) => $eOutgoingEvent['lastError']);

		$this->assertEquals([\invoicing\OutgoingEventLib::CONNECTION_MISSING, \invoicing\OutgoingEventLib::DEPOSIT_NOT_CASHED], $getReasons(), 'témoin : l\'encaissement attend la connexion, le remboursement attend l\'encaissement');

		\invoicing\OutgoingEventLib::releaseWaitingConnection($this->eStructure);

		$this->assertEquals([NULL, \invoicing\OutgoingEventLib::DEPOSIT_NOT_CASHED], $getReasons(), 'seul l\'encaissement est libéré');
		$this->assertEquals([NULL, 2], [$this->runQueue(), count($this->sent)], 'les deux partent au passage de la file');

	}

	/** La file les envoie dans l'ordre où ils sont nés : les deux partent au même passage. */
	public function testTheQueueSendsTheCashThenTheRefund(): void {

		[$ePass, $eInvoiceDeposit] = $this->subscribeWithDeposit();

		$this->refusal = 'Montant refusé';
		$eInvoicingDeposit = $this->transmit($eInvoiceDeposit);
		$this->transmit($this->cancelPass($ePass, $eInvoiceDeposit, $this->getDay(3)));
		$this->refusal = NULL;

		$this->assertEquals(NULL, $this->runQueue(), 'plus rien à revenir faire');
		$this->assertEquals([
			[$eInvoicingDeposit['partnerId'], ['5.5' => 2.29, '20' => 7.71], $this->getDay(0)],
			[$eInvoicingDeposit['partnerId'], ['5.5' => -2.29, '20' => -7.71], $this->getDay(3)],
		], $this->getSent());

	}

	/** L'encaissement parti hors de la file : le remboursement qu'il retenait repose la tâche. */
	public function testTheQueueComesBackOnceTheCashIsSent(): void {

		[$ePass, $eInvoiceDeposit] = $this->subscribeWithDeposit();

		$this->refusal = 'Montant refusé';
		$eInvoicingDeposit = $this->transmit($eInvoiceDeposit);
		$this->transmit($this->cancelPass($ePass, $eInvoiceDeposit, $this->getDay(3)));
		$this->refusal = NULL;

		$this->deleteTasks();

		\invoicing\OutgoingEventLib::dispatch(\invoicing\OutgoingEvent::model()
			->select(\invoicing\OutgoingEvent::getSelection())
			->whereInvoicing($eInvoicingDeposit)
			->whereStatus(\invoicing\OutgoingEvent::FAILED)
			->get(), $this->eStructure);

		$this->assertEquals(1, count($this->sent), 'l\'encaissement part');
		$this->assertEquals(1, $this->countTasks(), 'et le remboursement libéré repose sa tâche');
		$this->assertEquals([NULL, 2], [$this->runQueue(), count($this->sent)], 'le remboursement part, plus rien à revenir faire');
		$this->assertEquals([[\invoicing\OutgoingEvent::SENT, 2], [\invoicing\OutgoingEvent::SENT, 1]], $this->getStates($eInvoicingDeposit));

	}

	/**
	 * L'encaissement abandonné retient le remboursement sans faire revenir la tâche ; « statut final » le libère, et il est
	 * tenté au même passage : la tâche revient pour sa seconde tentative.
	 */
	public function testTheQueueStopsOnAnAbandonedCashAndNotOnAFinalStatus(): void {

		foreach([
			['Montant refusé', NULL, 0],
			[self::FINAL_STATUS, 2, 1],
		] as [$refusal, $minutes, $tasks]) {

			[$ePass, $eInvoiceDeposit] = $this->subscribeWithDeposit();

			$this->refusal = $refusal;
			$this->transmit($eInvoiceDeposit);
			$this->transmit($this->cancelPass($ePass, $eInvoiceDeposit, $this->getDay(3)));

			for($i = 0; $i < \invoicing\OutgoingEventLib::MAX_ATTEMPTS - 2; $i++) {
				$this->runQueue();
			}

			$this->deleteTasks();

			$this->assertEquals([$minutes, $tasks], [$this->runQueue(), $this->countTasks()], $refusal.' : la dernière tentative de l\'encaissement');

			// Le cas suivant repart d'une file vide
			\invoicing\OutgoingEvent::model()->all()->delete();

		}

	}

	/** L'encaissement parti entre la lecture et la mise en attente : le remboursement se libère lui-même. */
	public function testTheCashSentMeanwhileReleasesTheRefund(): void {

		[$ePass, $eInvoiceDeposit] = $this->subscribeWithDeposit();

		$this->refusal = 'Montant refusé';
		$eInvoicingDeposit = $this->transmit($eInvoiceDeposit);
		$this->transmit($this->cancelPass($ePass, $eInvoiceDeposit, $this->getDay(3)));
		$this->refusal = NULL;

		\invoicing\OutgoingEvent::model()
			->whereInvoicing($eInvoicingDeposit)
			->whereStatus(\invoicing\OutgoingEvent::FAILED)
			->update(['status' => \invoicing\OutgoingEvent::SENT]);

		$eOutgoingEvent = \invoicing\OutgoingEvent::model()
			->select(\invoicing\OutgoingEvent::getSelection())
			->whereInvoicing($eInvoicingDeposit)
			->whereStatus(\invoicing\OutgoingEvent::WAITING)
			->get();

		new \ReflectionMethod(\invoicing\OutgoingEventLib::class, 'waitDeposit')->invoke(NULL, $eOutgoingEvent, $this->eStructure, \payment\PaymentLib::getById($eOutgoingEvent['payment']));

		$this->assertEquals(NULL, \invoicing\OutgoingEvent::model()->whereId($eOutgoingEvent)->getValue('lastError'), 'plus rien ne le retient');

		$this->runQueue();

		$this->assertEquals(1, count($this->sent), 'il part au passage suivant');

	}

	/** Un avoir dont la synchronisation qui précède l'envoi apprend le refus de l'acompte, en envoi groupé puis seul. */
	public function testARefusalLearnedBeforeSendingStopsTheCreditNote(): void {

		// Sans build() : le numéro de TVA que la route attend de la structure n'est pas le sujet du cas
		\structure\Configuration::model()->whereStructure($this->eStructure)->update(['vatNumber' => 'FR32123456789']);
		$this->eStructure->conf()['vatNumber'] = 'FR32123456789';

		$property = new \ReflectionProperty(\invoicing\PlatformLib::class, 'platform');

		foreach([
			[\invoicing\InvoicingSetting::STATUS_REFUSED, 0],
			[\invoicing\InvoicingSetting::STATUS_RECEIVED, 1],
		] as [$pdpStatus, $expected]) {

			foreach(['groupé', 'seul'] as $mode) {

				[$ePass, $eInvoiceDeposit] = $this->subscribeWithDeposit();

				$eInvoicingDeposit = $this->transmit($eInvoiceDeposit);
				$eInvoice = $this->getInvoiceToSend($this->cancelPass($ePass, $eInvoiceDeposit, $this->getDay(3)));

				$this->assertTrue($eInvoice->acceptSendInvoicing(), 'témoin : la garde passe avant la synchronisation');

				$operations = $property->getValue();
				$synchronized = 0;
				$sent = 0;

				$operations['isPublicBeforeOpening'] = fn(): bool => FALSE;
				$operations['synchronize'] = function() use($eInvoicingDeposit, $pdpStatus, &$synchronized): void {
					$synchronized++;
					\invoicing\Invoicing::model()->update($eInvoicingDeposit, ['pdpStatus' => $pdpStatus]);
				};
				$operations['send'] = function() use(&$sent): \invoicing\Invoicing {
					$sent++;
					return new \invoicing\Invoicing();
				};
				$property->setValue(NULL, $operations);

				if($mode === 'groupé') {
					\selling\InvoiceLib::sendInvoicingCollection(new \Collection([$eInvoice]));
				} else {
					$this->sendAlone($eInvoice);
				}

				$this->assertEquals([1, $expected], [$synchronized, $sent], 'envoi '.$mode.', acompte '.$pdpStatus);

			}

		}

	}

	/** L'envoi par sa route, qui relit la facture en base et y prend le PDF et les adresses que le décor ne construit pas. */
	private function sendAlone(\selling\Invoice $eInvoice): void {

		$addresses = $eInvoice->extracts(['customerElectronicAddress', 'structureElectronicAddress']);

		// Sans build() : il interrogerait l'annuaire pour les adresses et le SIRET du décor
		\selling\Invoice::model()->update($eInvoice, ['content' => $eInvoice['content']] + $addresses);
		\selling\Customer::model()->update($eInvoice['customer'], ['siret' => '00000003400000']);
		\structure\Structure::model()->update($this->eStructure, ['siret' => '12345678900000']);

		$action = $this->runPageAs('ajax', 'selling/invoice', 'doSendInvoicing', 'POST', ['id' => $eInvoice['id']] + $addresses);

		// La plateforme simulée ne rend aucune facture : la route finit par ce message dans les deux cas, seul l'envoi les sépare
		$this->assertEquals([\FailAction::class, ['Invoice::notSentToPdp']], $this->describeAction($action));

	}

	/** Le règlement annulé dont l'encaissement attend encore : les deux partent au même jour, celui de l'encaissement. */
	public function testACanceledPaymentInTheQueueKeepsItsDay(): void {

		[$ePass, $eInvoiceDeposit] = $this->subscribeWithDeposit();

		$this->refusal = 'La facture liée est en cours de traitement';
		$this->transmit($eInvoiceDeposit);
		$this->refusal = NULL;

		\payment\Payment::model()
			->whereId($eInvoiceDeposit['depositPayment'])
			->update(['paidAt' => $this->getDay(2)]);

		$this->transmit($this->cancelDepositPayment($ePass, $eInvoiceDeposit, $this->getDay(4)));
		$this->retry(2);

		$this->assertEquals([$this->getDay(0), $this->getDay(0)], array_column($this->getSent(), 2), 'le jour que l\'encaissement en file porte');

	}

	/**
	 * L'encaissement abandonné : le remboursement attend, la fiche de l'acompte signale l'abandon, et le remboursement
	 * part une fois l'encaissement renvoyé, par le rapprochement bancaire ici.
	 */
	public function testTheRefundWaitsForAnAbandonedCash(): void {

		[$ePass, $eInvoiceDeposit] = $this->subscribeWithDeposit();

		$this->refusal = 'Montant refusé';
		$eInvoicingDeposit = $this->transmit($eInvoiceDeposit);
		$this->retry(\invoicing\OutgoingEventLib::MAX_ATTEMPTS);
		$this->refusal = NULL;

		$this->transmit($this->cancelPass($ePass, $eInvoiceDeposit, $this->getDay(3)));
		$this->retry(2);

		$this->assertEquals([[], [
			[\invoicing\OutgoingEvent::ABANDONED, 6],
			[\invoicing\OutgoingEvent::WAITING, 0],
		]], [$this->getSent(), $this->getStates($eInvoicingDeposit)], 'l\'encaissement abandonné retient le remboursement');

		$this->assertTrue($this->isSignaled($eInvoicingDeposit), 'signalé sur la fiche de l\'acompte');

		\invoicing\EventLib::addCashEventByPayment(\payment\PaymentLib::getById($eInvoiceDeposit['depositPayment']['id']), \invoicing\InvoicingLib::getById($eInvoicingDeposit));
		$this->retry(1);

		$this->assertEquals([['5.5' => 2.29, '20' => 7.71], ['5.5' => -2.29, '20' => -7.71]], array_column($this->getSent(), 1), 'l\'encaissement renvoyé, puis le remboursement');

	}

	/**
	 * « Statut final » : sur l'encaissement, la plateforme l'a déjà et le remboursement part ; sur le remboursement, elle
	 * garde un encaissement rendu, et le refus est signalé.
	 */
	public function testAFinalStatusOnTheRefundIsSignaled(): void {

		[$ePass, $eInvoiceDeposit] = $this->subscribeWithDeposit();

		$this->refusal = self::FINAL_STATUS;
		$eInvoicingDeposit = $this->transmit($eInvoiceDeposit);
		$this->retry(\invoicing\OutgoingEventLib::MAX_ATTEMPTS);

		$this->assertEquals([[\invoicing\OutgoingEvent::IGNORED, 6]], $this->getStates($eInvoicingDeposit), 'témoin : l\'encaissement que la plateforme a déjà, sans signalement');
		$this->assertFalse($this->isSignaled($eInvoicingDeposit));

		$this->transmit($this->cancelPass($ePass, $eInvoiceDeposit, $this->getDay(3)));
		$this->retry(\invoicing\OutgoingEventLib::MAX_ATTEMPTS);

		$this->assertEquals([\invoicing\OutgoingEvent::ABANDONED, 6], $this->getStates($eInvoicingDeposit)[1] ?? NULL, 'le remboursement refusé');
		$this->assertTrue($this->isSignaled($eInvoicingDeposit), 'signalé sur la fiche de l\'acompte');

	}

	/** La réponse au remboursement perdue : la plateforme l'a pris, à côté de l'encaissement, et il ne repart pas. */
	public function testALostAnswerIsAdopted(): void {

		[$ePass, $eInvoiceDeposit] = $this->subscribeWithDeposit();

		$eInvoicingDeposit = $this->transmit($eInvoiceDeposit);
		$eInvoiceCredit = $this->cancelPass($ePass, $eInvoiceDeposit, $this->getDay(3));

		$this->lost = TRUE;
		$this->transmit($eInvoiceCredit);
		$this->lost = FALSE;

		$this->assertEquals([\invoicing\OutgoingEvent::FAILED, 1], $this->getStates($eInvoicingDeposit)[1] ?? NULL, 'témoin : sans réponse');

		$this->retry(1);

		$this->assertEquals([2, \invoicing\OutgoingEvent::SENT, 990000000 + 2], [count($this->sent), $this->getStates($eInvoicingDeposit)[1][0], $this->getRefundPayment($eInvoiceCredit)['partnerId']], 'rien n\'est renvoyé, le remboursement garde l\'événement déjà enregistré');

	}

	/** Un second chemin qui déclare le même remboursement, en file ou parti, ne le double pas. */
	public function testTheRefundIsDeclaredOnce(): void {

		[$ePass, $eInvoiceDeposit] = $this->subscribeWithDeposit();

		$eInvoicingDeposit = $this->transmit($eInvoiceDeposit);
		$eInvoiceCredit = $this->cancelPass($ePass, $eInvoiceDeposit, $this->getDay(3));

		$this->refusal = 'La facture liée est en cours de traitement';
		$eInvoicingCredit = $this->transmit($eInvoiceCredit);
		$this->refusal = NULL;

		// Le rapprochement bancaire, puis un second enregistrement de l'envoi
		\invoicing\EventLib::addCashEventByPayment($this->getRefundPayment($eInvoiceCredit), $eInvoicingCredit);
		$this->declarePayments($eInvoiceCredit);
		$this->retry(1);
		$this->declarePayments($eInvoiceCredit);

		$this->assertEquals([2, 2, 0], [count($this->sent), $this->countEvents($eInvoicingDeposit), $this->countEvents($eInvoicingCredit)], 'un encaissement et un remboursement');

	}

	/** Un avoir déjà déclaré sous l'ancienne forme, parti ou en file : son remboursement ne repart pas sur l'acompte. */
	public function testACreditNoteDeclaredBeforeIsLeftAlone(): void {

		foreach([\invoicing\OutgoingEvent::SENT, \invoicing\OutgoingEvent::WAITING, \invoicing\OutgoingEvent::ABANDONED] as $status) {

			[$ePass, $eInvoiceDeposit] = $this->subscribeWithDeposit();

			$eInvoicingDeposit = $this->transmit($eInvoiceDeposit);
			$eInvoiceCredit = $this->cancelPass($ePass, $eInvoiceDeposit, $this->getDay(3));
			$eInvoicingCredit = $this->send($eInvoiceCredit);

			// L'ancienne déclaration, sur l'avoir : le produit ne l'écrit plus
			$eOutgoingEvent = \invoicing\OutgoingEventLib::save($eInvoicingCredit, \invoicing\InvoicingSetting::STATUS_CASHED, ePayment: $this->getRefundPayment($eInvoiceCredit));
			\invoicing\OutgoingEvent::model()->update($eOutgoingEvent, ['status' => $status]);

			$this->declarePayments($eInvoiceCredit);
			$this->declarePayments($eInvoiceDeposit);

			$this->assertEquals([1, 1], [$this->countEvents($eInvoicingDeposit), $this->countEvents($eInvoicingCredit)], $status.' : rien de plus sur l\'acompte');

		}

	}

	/**
	 * Un remboursement de 4 € rapproché sur l'avoir passé par la plateforme ne nomme pas le profil d'acompte
	 * (`\selling\InvoiceLib::getDepositByRefund()`) : il se déclare une fois, sur l'avoir. Que la plateforme l'ait rendu au
	 * profil d'une finale ou à celui d'un acompte, rien ne part en plus sur l'acompte.
	 */
	public function testARefundReconciledOnTheCreditNoteIsDeclaredOnce(): void {

		foreach([\invoicing\Invoicing::FINAL, \invoicing\Invoicing::DEPOSIT] as $profile) {

			$this->sent = [];

			[$ePass, $eInvoiceDeposit] = $this->subscribeWithDeposit();

			$eInvoicingDeposit = $this->transmit($eInvoiceDeposit);
			$eInvoiceCredit = $this->cancelPass($ePass, $eInvoiceDeposit, $this->getDay(3));
			$eInvoicingCredit = $this->send($eInvoiceCredit);

			// Sans build() : la synchronisation écrit ce que la plateforme rend, des totaux positifs
			\invoicing\Invoicing::model()->update($eInvoicingCredit, [
				'profile' => $profile,
				'priceExcludingVat' => -1 * $eInvoicingCredit['priceExcludingVat'],
				'priceIncludingVat' => -1 * $eInvoicingCredit['priceIncludingVat'],
				'vat' => -1 * $eInvoicingCredit['vat'],
				'vatByRate' => array_map(fn(array $vatByRate) => [
					'vatRate' => $vatByRate['vatRate'],
					'amount' => -1 * $vatByRate['amount'],
					'vat' => -1 * $vatByRate['vat'],
				], $eInvoicingCredit['vatByRate']),
			]);

			$eInvoicingCredit = \invoicing\InvoicingLib::getById($eInvoicingCredit['id']);

			$this->assertEquals([503, 10.0], [$eInvoicingCredit['type'], $eInvoicingCredit['priceIncludingVat']], $profile.' : témoin, l\'avoir tel que la plateforme le rend');

			// Un règlement payé, comme le rapprochement le pose
			$ePayment = $this->getRefund();
			$ePayment->merge([
				'amountIncludingVat' => -4.0,
				'status' => \payment\Payment::PAID,
				'invoice' => $eInvoiceCredit,
			]);

			\payment\PaymentTransactionLib::addCollection($eInvoicingCredit, new \Collection([$ePayment]), collected: TRUE);

			$ePayment = \payment\PaymentLib::getById($ePayment['id']);

			$this->assertTrue(\selling\InvoiceLib::getDepositByRefund($ePayment)->empty(), $profile.' : témoin, le règlement ne mène pas à l\'acompte');

			\invoicing\EventLib::addCashEventByPayment($ePayment, $eInvoicingCredit);

			$this->assertEquals([
				[$eInvoicingDeposit['partnerId'], ['5.5' => 2.29, '20' => 7.71], $this->getDay(0)],
				[$eInvoicingCredit['partnerId'], ['5.5' => -0.92, '20' => -3.08], $this->getDay(3)],
			], $this->getSent(), $profile.' : l\'encaissement de l\'acompte, puis ce remboursement sur l\'avoir');

		}

	}

	/** L'avoir d'un acompte que le client n'a pas reçu ou a refusé reste interne ; celui d'un acompte reçu ou annulé se transmet. */
	public function testTheCreditNoteOfARefusedDepositIsNotTransmitted(): void {

		[$ePass, $eInvoiceDeposit] = $this->subscribeWithDeposit();

		$eInvoicingDeposit = $this->transmit($eInvoiceDeposit);
		$eInvoiceCredit = $this->cancelPass($ePass, $eInvoiceDeposit, $this->getDay(3));

		foreach([
			[\invoicing\InvoicingSetting::STATUS_RECEIVED, TRUE],
			[\invoicing\InvoicingSetting::STATUS_REFUSED, FALSE],
			[\invoicing\InvoicingSetting::STATUS_REJECTED_BY_PLATFORM, FALSE],
			[\invoicing\InvoicingSetting::STATUS_API_REJECTED, FALSE],
			[\invoicing\InvoicingSetting::STATUS_API_INVALID, FALSE],
			[\invoicing\InvoicingSetting::STATUS_CANCELED, TRUE],
			// L'irrecevable n'est pas final : transmis de nouveau, l'acompte arrive et son avoir peut partir
			[\invoicing\InvoicingSetting::STATUS_INADMISSIBLE, FALSE],
			[\invoicing\InvoicingSetting::STATUS_RECEIVED, TRUE],
		] as [$pdpStatus, $expected]) {

			\invoicing\Invoicing::model()->update($eInvoicingDeposit, ['pdpStatus' => $pdpStatus]);

			$eInvoice = $this->getInvoiceToSend($eInvoiceCredit);

			$this->assertTrue($eInvoice->acceptDownloadInvoicing(), 'témoin : l\'avoir a tout ce qu\'un envoi demande');
			$this->assertEquals($expected, $eInvoice->acceptSendInvoicing(), 'acompte '.$pdpStatus);
			$this->assertEquals($expected, new \ReflectionMethod(\selling\InvoiceUi::class, 'getInvoicingCase')->invoke(new \selling\InvoiceUi(), $eInvoice) !== NULL, 'la fiche ne propose l\'envoi que de celui qui peut partir, acompte '.$pdpStatus);

		}

	}

	/** L'acompte rejeté pour doublon poursuit son cycle par sa première occurrence : son avoir se transmet. */
	public function testTheCreditNoteOfADuplicateDepositIsTransmitted(): void {

		[$ePass, $eInvoiceDeposit] = $this->subscribeWithDeposit();

		$eInvoicingFirst = $this->send($eInvoiceDeposit);
		$eInvoicingDuplicate = $this->send($eInvoiceDeposit);

		\invoicing\Invoicing::model()->update($eInvoicingDuplicate, ['pdpStatus' => \invoicing\InvoicingSetting::STATUS_REJECTED_BY_PLATFORM]);

		// Sans build() : l'événement naît de la synchronisation de la plateforme, qui pose le motif tel quel
		\invoicing\EventLib::create(new \invoicing\Event([
			'partnerId' => $eInvoicingDuplicate['partnerId'],
			'partner' => 1,
			'invoicing' => $eInvoicingDuplicate,
			'statusCode' => \invoicing\InvoicingSetting::STATUS_REJECTED_BY_PLATFORM,
			'statusText' => 'Rejetée',
			'reason' => \invoicing\InvoicingSetting::DUPLICATE_REASONS[0],
			'createdAt' => \Clock::datetime(),
		]));

		$eInvoiceCredit = $this->cancelPass($ePass, $eInvoiceDeposit, $this->getDay(3));

		$this->assertTrue($this->getInvoiceToSend($eInvoiceCredit)->acceptSendInvoicing(), 'la première occurrence tient');

		\invoicing\Invoicing::model()->update($eInvoicingFirst, ['pdpStatus' => \invoicing\InvoicingSetting::STATUS_REFUSED]);

		$this->assertFalse($this->getInvoiceToSend($eInvoiceCredit)->acceptSendInvoicing(), 'refusée elle aussi, plus rien ne tient l\'acompte');

	}

	/** L'avoir avec le PDF et les deux adresses, en mémoire : le décor ne construit pas l'un et ne demande les autres à aucun annuaire. */
	private function getInvoiceToSend(\selling\Invoice $eInvoice): \selling\Invoice {

		return \selling\InvoiceLib::getById($eInvoice['id'])->merge([
			'content' => new \selling\PdfContent(['id' => 1]),
			'customerElectronicAddress' => '0225:000000034_ACHATS',
			'structureElectronicAddress' => '0225:123456789_STD',
		]);

	}

	/**
	 * L'abonnement d'un professionnel, dont la première échéance est réglée au jour 0 : aujourd'hui, ou le dernier jour
	 * facturé de la structure.
	 *
	 * @return array{Pass, \selling\Invoice}
	 */
	private function subscribeWithDeposit(): array {

		$this->today = max($this->today, \selling\InvoiceLib::getLastDate($this->eStructure) ?? $this->today);
		$this->setClock($this->getDay(0));

		$ePass = $this->subscribePro($this->createOffer(), ['payments' => 3] + $this->getPaid(\Clock::date()));

		$this->generateDeposits(\selling\SaleLib::getById($ePass['sale']['id']));

		$eInvoiceDeposit = \selling\Invoice::model()
			->select(\selling\Invoice::getSelection())
			->whereDepositSale($ePass['sale'])
			->whereCreditNoteOf(NULL)
			->get();

		$this->assertDecorPresent($eInvoiceDeposit->notEmpty() and $eInvoiceDeposit['priceIncludingVat'] === 10.0, 'une facture d\'acompte de 10 €');

		return [PassLib::getById($ePass['id']), $eInvoiceDeposit];

	}

	/** La résiliation, remboursée à la date donnée, et l'avoir qu'elle fait de l'acompte. */
	private function cancelPass(Pass $ePass, \selling\Invoice $eInvoiceDeposit, string $date): \selling\Invoice {

		$this->setClock($date);

		$this->assertTrue(PassLib::cancel(new Pass(['id' => $ePass['id'], 'canceledReason' => 'Déménagement', 'cancelEnd' => 0]), $this->getRefund()), 'résilié');

		return $this->getCreditNote($eInvoiceDeposit);

	}

	/** Le règlement annulé à la date donnée, l'abonnement continuant, et l'avoir de l'acompte. */
	private function cancelDepositPayment(Pass $ePass, \selling\Invoice $eInvoiceDeposit, string $date): \selling\Invoice {

		$this->setClock($date);

		$this->creditFirstDeposit($ePass);

		return $this->getCreditNote($eInvoiceDeposit);

	}

	private function getCreditNote(\selling\Invoice $eInvoiceDeposit): \selling\Invoice {

		self::generateDeposits($eInvoiceDeposit['depositSale']);

		return \selling\Invoice::model()
			->select(\selling\Invoice::getSelection())
			->whereCreditNoteOf($eInvoiceDeposit)
			->get();

	}

	/** La facture transmise, puis ses règlements déclarés. */
	private function transmit(\selling\Invoice $eInvoice): \invoicing\Invoicing {

		$eInvoicing = $this->send($eInvoice);

		$this->declarePayments($eInvoice);

		return $eInvoicing;

	}

	private function declarePayments(\selling\Invoice $eInvoice): void {

		$eInvoice = \selling\InvoiceLib::getById($eInvoice['id']);

		foreach($eInvoice['cPayment'] as $ePayment) {
			if($ePayment->acceptSendToPartner()) {
				\invoicing\EventLib::addCashEventByPayment($ePayment, $eInvoice);
			}
		}

	}

	/** Ce que la plateforme a accepté, dans l'ordre : la facture, les montants par taux et le jour. */
	private function getSent(): array {

		return array_map(function(array $sent): array {

			$reportedData = $sent['options']['reported_data'];

			$this->assertEquals([\invoicing\InvoicingSetting::STATUS_CASHED, 1], [$sent['status'], count(array_unique(array_column($reportedData, 'date')))], 'un encaissement, à un seul jour');

			return [
				$sent['partnerId'],
				array_map(fn(float $amount) => round($amount, 2), array_column($reportedData, 'amount', 'value_percent')),
				$reportedData[0]['date'],
			];

		}, $this->sent);

	}

	private function countEvents(\invoicing\Invoicing $eInvoicing): int {
		return \invoicing\OutgoingEvent::model()->whereInvoicing($eInvoicing)->count();
	}

	/** L'état et le nombre de tentatives de chaque déclaration de la facture, dans l'ordre de leur mise en file. */
	private function getStates(\invoicing\Invoicing $eInvoicing): array {

		$states = [];

		foreach(\invoicing\OutgoingEvent::model()
			->select(['id', 'status', 'attempts'])
			->whereInvoicing($eInvoicing)
			->sort(['id' => SORT_ASC])
			->getCollection() as $eOutgoingEvent) {
			$states[] = [$eOutgoingEvent['status'], $eOutgoingEvent['attempts']];
		}

		return $states;

	}

	/** La fiche signale-t-elle une déclaration qui n'a pas abouti ? */
	private function isSignaled(\invoicing\Invoicing $eInvoicing): bool {

		return \invoicing\OutgoingEventLib::delegateByInvoicing()
			->whereInvoicing($eInvoicing)
			->exists();

	}

	/** La tâche de la file, au prochain essai : NULL quand elle finit, ses minutes quand elle se reporte. */
	private function runQueue(): ?int {

		\invoicing\OutgoingEvent::model()
			->whereStatus(\invoicing\OutgoingEvent::FAILED)
			->update(['nextTryAt' => new \Sql('NOW()')]);

		try {
			\invoicing\OutgoingEventLib::retryByTask(new \queue\Task(['reference' => $this->eStructure['id']]));
		} catch(\queue\TaskPostponed $postponed) {
			return $postponed->minutes;
		}

		return NULL;

	}

	private function countTasks(): int {
		return \queue\Task::model()->whereAction(\invoicing\OutgoingEventLib::RETRY)->whereReference($this->eStructure['id'])->count();
	}

	private function deleteTasks(): void {
		\queue\Task::model()->whereAction(\invoicing\OutgoingEventLib::RETRY)->whereReference($this->eStructure['id'])->delete();
	}

	/** Les passages de la file, chacun à l'heure de la tentative suivante. */
	private function retry(int $number): void {

		for($i = 0; $i < $number; $i++) {

			\invoicing\OutgoingEvent::model()
				->whereStatus(\invoicing\OutgoingEvent::FAILED)
				->update(['nextTryAt' => new \Sql('NOW()')]);

			\invoicing\OutgoingEventLib::retryPending($this->eStructure);

		}

	}

	private function getDay(int $days): string {
		return date('Y-m-d', strtotime($this->today.' '.$days.' days'));
	}

}
?>
