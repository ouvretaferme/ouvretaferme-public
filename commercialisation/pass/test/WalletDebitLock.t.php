<?php
namespace pass;

/**
 * Une part que la cagnotte règle ou reprend sur un abonnement, au même instant que celle d'un autre ou que la
 * souscription d'un autre (`PassLib::debitWallet()`, `refundWallet()`) : aucun des deux n'attend l'autre, et une part ne
 * se règle qu'une fois.
 *
 * Lus sous verrou par leur vente, les règlements d'une souscription tiendraient l'intervalle de l'index où l'autre insère
 * le sien, qu'elle en ait déjà ou non (`\payment\PaymentTransactionLib::getPaidForUpdate()`). Deux personnes y feraient un
 * interblocage. Ici la première s'arrête, ses verrous pris, le temps que l'autre aille au bout
 * (`SimultaneousDatabaseFixture::play()`) : la même faute fait attendre l'autre insertion, et `playNeighbor()` le constate.
 * `testSecondPartInTwoProcesses()` joue l'interblocage lui-même, chaque geste dans son processus.
 *
 * Un crédit règle les parts une fois validé, chacune dans une transaction qui commence par la fiche
 * (`PaymentObserverLib::walletCreated()`), et « Marquer livrée » comme « Remettre à livrer » tiennent la fiche avant leur
 * première lecture simple : aucun des trois n'ignore la part qu'un autre règle pendant qu'il attend. La vente porte les
 * règlements de tous, et sa dernière signature aussi (`assertSaleFollowsPayments()`).
 *
 * Les livraisons ont le même intervalle dans leur index : une souscription y insère les siennes en tenant la signature,
 * que le débit attend (`DeliveryLib::getPositionsDoneForUpdate()`).
 *
 * Le décor est validé en base (`SimultaneousFixtureTest`), celui de `PassFixtureTest` vivant dans la transaction du cas,
 * que la seconde connexion ne voit pas. Les ventes du cas naissent entre deux ventes réglées
 * (`createBetweenSettled()`), pour ne partager leur intervalle qu'entre elles, et les livraisons d'une souscription avant
 * celles d'un autre abonnement (`subscribeBeforeNeighbor()`).
 *
 * Lancement : dev/test package=pass file=WalletDebitLock
 */
class WalletDebitLockTest extends SimultaneousFixtureTest {

	const DECOR = 'Décor WalletDebitLock';

	// Le jour de la première livraison
	const DELIVERY = '2026-12-10 10:00:00';

	// Le prix d'une des quatre livraisons
	const PART = 10.0;

	private \structure\Structure $eStructureNeighbor;

	private Offer $eOffer;

	/**
	 * F9 et F11, où aucun test ne compte ce que le décor valide. La plupart des tests écrivent dans F1 : l'un d'eux y tient
	 * la signature jusqu'à la fin de sa transaction, et l'autre personne n'attend que `SimultaneousDatabaseFixture::LOCK_WAIT`
	 * secondes.
	 */
	public function init(): void {

		$this->eStructure = \structure\StructureLib::getById(\structure\FixtureLib::F9);
		$this->eStructureNeighbor = \structure\StructureLib::getById(\structure\FixtureLib::F11);

		$this->cStructure = new \Collection([$this->eStructure, $this->eStructureNeighbor]);

	}

	public function setUp(): void {

		parent::setUp();

		$this->setClock(self::DELIVERY);

		$this->eOffer = $this->createOffer(['paymentMode' => Offer::WALLET]);

	}

	/** Deux clients crédités ensemble, dont une livraison déjà faite attendait un solde : chacun règle sa part. */
	public function testTwoCredits(): void {

		$eCustomer = $this->createCustomer($this->eStructure, 0.0);
		$eCustomerNeighbor = $this->createCustomer($this->eStructure, 0.0);

		[$ePass, $ePassNeighbor] = $this->createBetweenSettled(fn() => [
			$this->subscribeOwing($eCustomer),
			$this->subscribeOwing($eCustomerNeighbor),
		]);

		SimultaneousDatabaseFixture::play(
			fn() => $this->credit($eCustomer, 20.0),
			$this->isDebitReady($ePass),
			fn() => $this->playNeighbor(fn() => $this->credit($eCustomerNeighbor, 30.0))
		);

		$this->assertEquals([10.0, 10.0, \selling\Sale::PARTIAL_PAID], $this->readSettled($ePass), 'la part est réglée une fois');
		$this->assertEquals([10.0, 20.0, \selling\Sale::PARTIAL_PAID], $this->readSettled($ePassNeighbor), 'celle du voisin aussi');

	}

	/** Un client crédité pendant que la première livraison d'un autre est marquée livrée. */
	public function testCreditDuringDone(): void {

		$eCustomer = $this->createCustomer($this->eStructure, 0.0);

		[$ePass, $ePassNeighbor] = $this->createBetweenSettled(fn() => [
			$this->subscribeOwing($eCustomer),
			$this->subscribePlanned($this->eOffer, $this->eCustomer),
		]);

		SimultaneousDatabaseFixture::play(
			fn() => $this->credit($eCustomer, 20.0),
			$this->isDebitReady($ePass),
			fn() => $this->playNeighbor(fn() => $this->assertTrue($this->done($ePassNeighbor), 'témoin : la livraison du voisin est faite'))
		);

		$this->assertEquals([10.0, 10.0, \selling\Sale::PARTIAL_PAID], $this->readSettled($ePass), 'la part attendue est réglée');
		$this->assertEquals([10.0, 90.0, \selling\Sale::PARTIAL_PAID], $this->readSettled($ePassNeighbor), 'celle de la livraison faite aussi');

	}

	/** Deux premières livraisons marquées livrées ensemble, chacune dans sa structure. */
	public function testTwoDone(): void {

		$eOfferNeighbor = $this->createOffer([
			'structure' => $this->eStructureNeighbor,
			'product' => $this->createProduct($this->eStructureNeighbor),
			'paymentMode' => Offer::WALLET
		]);

		$eCustomerNeighbor = $this->createCustomer($this->eStructureNeighbor, 50.0);

		[$ePass, $ePassNeighbor] = $this->createBetweenSettled(fn() => [
			$this->subscribePlanned($this->eOffer, $this->eCustomer),
			$this->subscribePlanned($eOfferNeighbor, $eCustomerNeighbor),
		]);

		$done = SimultaneousDatabaseFixture::play(
			fn() => $this->done($ePass),
			$this->isDebitReady($ePass),
			fn() => $this->playNeighbor(fn() => $this->assertTrue(
				$this->inStructure($this->eStructureNeighbor, fn() => $this->done($ePassNeighbor)),
				'témoin : la livraison de l\'autre structure est faite'
			))
		);

		$this->assertTrue($done, 'la livraison est faite');
		$this->assertEquals(['2026-12-10', Delivery::DONE], $this->readDelivery($ePass, 1));
		$this->assertEquals(['2026-12-10', Delivery::DONE], $this->readDelivery($ePassNeighbor, 1));

		$this->assertEquals([10.0, 90.0, \selling\Sale::PARTIAL_PAID], $this->readSettled($ePass), 'sa part est réglée');
		$this->assertEquals([10.0, 40.0, \selling\Sale::PARTIAL_PAID], $this->readSettled($ePassNeighbor), 'celle de l\'autre structure aussi');

	}

	/** Un client crédité à sa deuxième part, pendant qu'est marquée livrée la première livraison d'un voisin souscrit après. */
	public function testSecondPartBeforeNeighbor(): void {
		$this->playSecondPart(neighborFirst: FALSE);
	}

	/** Le même, le voisin souscrit avant : le verrou d'une vente réglée tient l'intervalle des deux côtés. */
	public function testSecondPartAfterNeighbor(): void {
		$this->playSecondPart(neighborFirst: TRUE);
	}

	private function playSecondPart(bool $neighborFirst): void {

		$eCustomer = $this->createCustomer($this->eStructure, 0.0);

		[$ePass, $ePassNeighbor] = $this->subscribeSecondPart($eCustomer, $neighborFirst);

		SimultaneousDatabaseFixture::play(
			fn() => $this->credit($eCustomer, 20.0),
			$this->isDebitReady($ePass),
			fn() => $this->playNeighbor(fn() => $this->assertTrue($this->done($ePassNeighbor), 'témoin : la livraison du voisin est faite'))
		);

		$this->assertEquals([20.0, 10.0, \selling\Sale::PARTIAL_PAID], $this->readSettled($ePass), 'la deuxième part est réglée');
		$this->assertEquals([10.0, 90.0, \selling\Sale::PARTIAL_PAID], $this->readSettled($ePassNeighbor), 'celle de la livraison faite aussi');

	}

	/**
	 * La même deuxième part, chaque geste dans son processus. La livraison du voisin signe sa vente, puis attend celle de
	 * son abonnement, que le cas tient ; le crédit insère son règlement, puis attend la signature. La vente rendue, la
	 * livraison insère le sien : si le crédit tenait l'intervalle, chacun attendrait l'autre, et MySQL en annulerait un.
	 *
	 * Les deux processus sont à l'heure réelle. Une table de signatures vide interbloquerait deux premières signatures : la
	 * première part en a écrit une.
	 */
	public function testSecondPartInTwoProcesses(): void {

		$eCustomer = $this->createCustomer($this->eStructure, 0.0);

		[$ePass, $ePassNeighbor] = $this->subscribeSecondPart($eCustomer);

		$programs = [];

		try {

			\selling\Sale::model()->beginTransaction();

			$this->assertTrue(\selling\Sale::model()->lockForUpdate($ePassNeighbor['sale']), 'témoin : la vente du voisin est tenue');

			$programs['la livraison'] = $this->startConnected('$eDelivery = \pass\Delivery::model()
				->select(\pass\Delivery::getSelection() + ["pass" => \pass\Pass::getSelection()])
				->whereId('.(int)$this->getDelivery($ePassNeighbor, 1)['id'].')
				->get();
				\pass\DeliveryLib::done($eDelivery);', $connection);

			$this->assertBlocked(
				$connection,
				fn(string $query) => $this->findLock([$query], $ePassNeighbor['sale']) !== NULL,
				'la livraison attend la vente de l\'abonnement'
			);

			$programs['le crédit'] = $this->startConnected($this->getCreditCode($eCustomer, 20.0), $connection);

			$this->assertBlocked(
				$connection,
				fn(string $query) => $this->isLock($query, \securing\Signature::model()),
				'le crédit attend la signature'
			);

			\selling\Sale::model()->commit();

			$results = array_map(fn(\TestProgram $program): array => $program->finish(), $programs);

		} finally {

			// Arrêtés avant que la vente soit rendue : ils la prendraient, et écriraient derrière le retrait du décor
			foreach($programs as $program) {
				$program->stop();
			}

			if(\selling\Sale::model()->inTransaction()) {
				\selling\Sale::model()->rollBack();
			}

		}

		foreach($results as $label => $result) {

			$output = trim($result['output'].' '.$result['errors']);
			$canceled = str_contains($output, 'Deadlock found');

			$this->assertFalse($canceled, 'MySQL n\'annule pas '.$label);

			// Sans le texte de MySQL : il se lirait comme la gêne d'un autre test lancé au même moment
			$this->assertTrue(($canceled or $result['code'] === 0), $label.' va au bout : '.($canceled ? '' : $output));

		}

		$this->assertEquals([20.0, 10.0, \selling\Sale::PARTIAL_PAID], $this->readSettled($ePass), 'la deuxième part est réglée');
		$this->assertEquals(['2026-12-10', Delivery::DONE], $this->readDelivery($ePassNeighbor, 1));
		$this->assertEquals([10.0, 90.0, \selling\Sale::PARTIAL_PAID], $this->readSettled($ePassNeighbor), 'celle de la livraison faite aussi');

	}

	/** « Remettre à livrer » une livraison dont la part est réglée, pendant la première part d'un voisin. */
	public function testUndoDuringCredit(): void {

		$eCustomer = $this->createCustomer($this->eStructure, 0.0);
		$eCustomerNeighbor = $this->createCustomer($this->eStructure, 0.0);

		[$ePass, $ePassNeighbor] = $this->createBetweenSettled(fn() => [
			$this->subscribeOwing($eCustomer),
			$this->subscribeOwing($eCustomerNeighbor),
		]);

		$this->credit($eCustomer, 20.0);

		$this->assertEquals([10.0, 10.0, \selling\Sale::PARTIAL_PAID], $this->readSettled($ePass), 'témoin : la part est réglée');

		$eDelivery = $this->getDelivery($ePass, 1);

		$undone = SimultaneousDatabaseFixture::play(
			fn() => DeliveryLib::undo($eDelivery),
			$this->isDebitReady($ePass),
			fn() => $this->playNeighbor(fn() => $this->credit($eCustomerNeighbor, 20.0))
		);

		$this->assertTrue($undone, 'la livraison se remet à livrer');
		$this->assertEquals(['2026-12-10', Delivery::PLANNED], $this->readDelivery($ePass, 1));
		$this->assertEquals([0.0, 20.0, \selling\Sale::NOT_PAID], $this->readSettled($ePass), 'sa part revient à la cagnotte');
		$this->assertEquals([10.0, 10.0, \selling\Sale::PARTIAL_PAID], $this->readSettled($ePassNeighbor), 'celle du voisin est réglée');

	}

	/** Un client crédité pendant qu'un autre souscrit : les livraisons du second s'écrivent sans attendre. */
	public function testSubscriptionDuringCredit(): void {

		$eCustomer = $this->createCustomer($this->eStructure, 0.0);

		[$ePass, $ePassNeighbor] = $this->subscribeBeforeNeighbor($eCustomer);

		SimultaneousDatabaseFixture::play(
			fn() => $this->credit($eCustomer, 20.0),
			$this->isDebitReady($ePass),
			fn() => $this->playNeighbor(fn() => $this->createDeliveries($ePassNeighbor))
		);

		$this->assertEquals([10.0, 10.0, \selling\Sale::PARTIAL_PAID], $this->readSettled($ePass), 'la part est réglée');
		$this->assertEquals(count(self::DATES), Delivery::model()->wherePass($ePassNeighbor)->count(), 'les livraisons du voisin sont écrites');

	}

	/** Une livraison annulée pendant qu'un autre souscrit, ce que la cagnotte a réglé en trop se relisant de même. */
	public function testSubscriptionDuringCancel(): void {

		$eCustomer = $this->createCustomer($this->eStructure, 0.0);

		[$ePass, $ePassNeighbor] = $this->subscribeBeforeNeighbor($eCustomer);

		$this->credit($eCustomer, 20.0);

		$canceled = SimultaneousDatabaseFixture::play(
			fn() => DeliveryLib::cancel($this->getDelivery($ePass, 2)),
			// Les règlements, que `PassLib::refundWallet()` lit après les livraisons faites
			fn(string $query) => $this->isLock($query, \payment\Payment::model()),
			fn() => $this->playNeighbor(fn() => $this->createDeliveries($ePassNeighbor))
		);

		$this->assertTrue($canceled, 'la livraison est annulée');
		$this->assertEquals(['2026-12-17', Delivery::CANCELED], $this->readDelivery($ePass, 2));
		$this->assertEquals([10.0, 10.0, \selling\Sale::PARTIAL_PAID], $this->readSettled($ePass), 'la part de la livraison faite reste réglée');
		$this->assertEquals(count(self::DATES), Delivery::model()->wherePass($ePassNeighbor)->count(), 'les livraisons du voisin sont écrites');

	}

	/**
	 * Une livraison faite pendant qu'un crédit attend la fiche du client, dans une transaction qui a déjà lu : sa part se
	 * règle, bien que la vue de la transaction la donne encore à faire.
	 */
	public function testDoneDuringCredit(): void {

		$eCustomer = $this->createCustomer($this->eStructure, 0.0);

		$ePass = $this->subscribe($this->eOffer, $eCustomer);

		SimultaneousDatabaseFixture::play(
			function() use($ePass, $eCustomer): void {

				Pass::model()->beginTransaction();

					// La première lecture simple fixe la vue
					$this->readDelivery($ePass, 1);

					$this->credit($eCustomer, 20.0);

					$this->assertEquals(['2026-12-10', Delivery::PLANNED], $this->readDelivery($ePass, 1), 'témoin : la vue est d\'avant la livraison faite');

				Pass::model()->commit();

			},
			fn(string $query) => $this->isLock($query, \selling\Customer::model()),
			fn() => $this->setDone($ePass, 1)
		);

		$this->assertEquals([10.0, 10.0, \selling\Sale::PARTIAL_PAID], $this->readSettled($ePass), 'la part de la livraison faite est réglée');

	}

	/**
	 * Un trop-perçu versé dans la cagnotte pendant qu'un crédit règle la première part : le versement, qui attendait la
	 * fiche du client, trouve la part réglée et ne la règle pas une seconde fois.
	 */
	public function testPartSettledMeanwhile(): void {

		$eCustomer = $this->createCustomer($this->eStructure, 0.0);

		$ePass = $this->subscribeOwing($eCustomer);
		$eSaleOverpaid = $this->createSettledSale($eCustomer, 10.0, 15.0);

		SimultaneousDatabaseFixture::play(
			fn() => \payment\OverpaidLib::update(\selling\SaleLib::getById($eSaleOverpaid['id']), \selling\Sale::WALLET),
			fn(string $query) => $this->isLock($query, \selling\Customer::model()),
			fn() => $this->credit($eCustomer, 20.0)
		);

		$this->assertEquals([10.0, 15.0, \selling\Sale::PARTIAL_PAID], $this->readSettled($ePass), 'le trop-perçu de 5 € est versé, la part réglée une fois');

		$this->credit($eCustomer, 5.0);

		$this->assertEquals([10.0, 20.0, \selling\Sale::PARTIAL_PAID], $this->readSettled($ePass), 'un crédit de plus ne la règle pas non plus');

	}

	/**
	 * Un crédit règle la part pendant qu'un second attend la fiche du même client, dans une transaction qui a déjà lu : la
	 * vue de celle-ci ignore ce règlement, et la part ne se règle pas une seconde fois.
	 */
	public function testPartSettledDuringCredit(): void {

		$eCustomer = $this->createCustomer($this->eStructure, 0.0);

		$ePass = $this->createBetweenSettled(fn() => $this->subscribeOwing($eCustomer));

		SimultaneousDatabaseFixture::play(
			fn() => $this->playInOldView($ePass, function() use($ePass, $eCustomer): void {

				$this->credit($eCustomer, 20.0);

				$this->assertEquals(0.0, $this->readSettled($ePass)[0], 'témoin : la vue est d\'avant le règlement de l\'autre crédit');

			}),
			fn(string $query) => $this->isLock($query, \selling\Customer::model()),
			fn() => $this->credit($eCustomer, 20.0)
		);

		$this->assertEquals([10.0, 30.0, \selling\Sale::PARTIAL_PAID], $this->readSettled($ePass), 'les deux crédits comptent, la part est réglée une fois');

	}

	/**
	 * Le même, deux parts dues : chaque crédit règle la sienne. La seconde se règle une fois le second crédit validé, donc
	 * sans rien lire dans sa vue : la vente porte les deux règlements, et une signature de plus, qui les compte tous les deux.
	 */
	public function testTwoPartsSettledByTwoCredits(): void {

		$eCustomer = $this->createCustomer($this->eStructure, 0.0);

		$ePass = $this->createBetweenSettled(fn() => $this->subscribeTwoParts($eCustomer));
		$signatures = NULL;

		SimultaneousDatabaseFixture::play(
			fn() => $this->playInOldView($ePass, function() use($ePass, $eCustomer): void {

				$this->credit($eCustomer, 20.0);

				$this->assertEquals(0.0, $this->readSettled($ePass)[0], 'témoin : la vue est d\'avant le règlement de l\'autre crédit, et celui-ci n\'a encore rien réglé');

			}),
			fn(string $query) => $this->isLock($query, \selling\Customer::model()),
			function() use($ePass, $eCustomer, &$signatures): void {

				$this->credit($eCustomer, 20.0);

				$this->assertEquals([20.0, 0.0, \selling\Sale::PARTIAL_PAID], $this->readSettled($ePass), 'témoin : l\'autre crédit a réglé la première part');

				$signatures = $this->countSignatures($ePass);

			}
		);

		$this->assertEquals([40.0, 0.0, \selling\Sale::PAID], $this->readSettled($ePass), 'les deux parts sont réglées');
		$this->assertSaleFollowsPayments($ePass, 40.0);
		$this->assertEquals($signatures + 1, $this->countSignatures($ePass), 'le second règlement signe la vente une fois');
		$this->assertControlSilent($ePass);

	}

	/**
	 * « Remettre à livrer » une livraison dont un crédit règle la part pendant que le geste attend la fiche du client : la
	 * part est rendue, et la vente porte toujours celle de l'autre livraison. `DeliveryLib::undo()` tient la fiche avant sa
	 * première lecture simple, sans quoi il ne verrait pas ce règlement et le laisserait sur la vente.
	 */
	public function testUndoOfPartSettledMeanwhile(): void {

		$eCustomer = $this->createCustomer($this->eStructure, 0.0);

		$ePass = $this->createBetweenSettled(fn() => $this->subscribeOwing($eCustomer));

		$this->credit($eCustomer, 10.0);
		$this->assertEquals([10.0, 0.0, \selling\Sale::PARTIAL_PAID], $this->readSettled($ePass), 'témoin : la première part est réglée');

		$eDelivery = $this->setDone($ePass, 2);

		$undone = SimultaneousDatabaseFixture::play(
			fn() => DeliveryLib::undo($eDelivery),
			fn(string $query) => $this->isLock($query, \selling\Customer::model()),
			function() use($ePass, $eCustomer): void {
				$this->credit($eCustomer, 10.0);
				$this->assertEquals([20.0, 0.0, \selling\Sale::PARTIAL_PAID], $this->readSettled($ePass), 'témoin : le crédit a réglé la seconde part');
			}
		);

		$this->assertTrue($undone, 'la livraison se remet à livrer');
		$this->assertEquals([10.0, 10.0, \selling\Sale::PARTIAL_PAID], $this->readSettled($ePass), 'la seconde part, réglée puis rendue, est sur la cagnotte');
		$this->assertSaleFollowsPayments($ePass, 10.0);
		$this->assertControlSilent($ePass);

	}

	/**
	 * « Marquer livrée » une livraison pendant qu'un crédit règle la part d'une autre, déjà faite : `DeliveryLib::done()` tient
	 * la fiche avant sa première lecture simple, et ne règle que la part de la sienne.
	 */
	public function testDoneOfPartSettledMeanwhile(): void {

		$eCustomer = $this->createCustomer($this->eStructure, 0.0);

		$ePass = $this->createBetweenSettled(fn() => $this->subscribePlanned($this->eOffer, $eCustomer));
		$this->setDone($ePass, 2);

		$done = SimultaneousDatabaseFixture::play(
			fn() => $this->done($ePass),
			fn(string $query) => $this->isLock($query, \selling\Customer::model()),
			function() use($ePass, $eCustomer): void {
				// De quoi régler trois parts : un réglé qui oublierait la première en débiterait deux
				$this->credit($eCustomer, 30.0);
				$this->assertEquals([10.0, 20.0, \selling\Sale::PARTIAL_PAID], $this->readSettled($ePass), 'témoin : le crédit a réglé la livraison faite');
			}
		);

		$this->assertTrue($done, 'la livraison est faite');
		$this->assertEquals(['2026-12-10', Delivery::DONE], $this->readDelivery($ePass, 1));
		$this->assertEquals([20.0, 10.0, \selling\Sale::PARTIAL_PAID], $this->readSettled($ePass), 'une part de plus est réglée, et une seule');
		$this->assertSaleFollowsPayments($ePass, 20.0);
		$this->assertControlSilent($ePass);

	}

	/**
	 * Le réglé porté par la vente diffère de ses règlements : ce sont eux qui font foi, et un crédit de plus ne règle pas de
	 * nouveau la part que la vente oublie.
	 */
	public function testPaidAmountTooLow(): void {

		$eCustomer = $this->createCustomer($this->eStructure, 0.0);

		$ePass = $this->createBetweenSettled(fn() => $this->subscribeOwing($eCustomer));
		$this->setDone($ePass, 2);

		$this->credit($eCustomer, 20.0);

		$this->assertEquals([20.0, 0.0, \selling\Sale::PARTIAL_PAID], $this->readSettled($ePass), 'témoin : les deux parts sont réglées');

		// Sans `recalculate()`, qui écrirait ici le montant juste
		\selling\Sale::model()->update($ePass['sale'], ['paymentAmount' => self::PART]);

		$this->credit($eCustomer, 10.0);

		$this->assertEquals([20.0, 10.0, \selling\Sale::PARTIAL_PAID], $this->readSettled($ePass), 'le crédit reste sur la cagnotte');

	}

	/**
	 * « Remettre à livrer » la dernière livraison d'un résilié hors cagnotte qui n'a rien réglé, pendant la première part
	 * d'un autre abonnement (`PassLib::fillUndoCanceled()`).
	 */
	public function testUndoCanceledDuringCredit(): void {

		$eOfferOnce = $this->createOffer();
		$eCustomerNeighbor = $this->createCustomer($this->eStructure, 0.0);

		[$ePass, $ePassNeighbor] = $this->createBetweenSettled(fn() => [
			$this->createPass($eOfferOnce, ['2026-12-10'], ['paymentStatus' => NULL]),
			$this->subscribeOwing($eCustomerNeighbor),
		]);

		$eDelivery = $this->setDone($ePass, 1);

		// Résilié avant cette livraison, qu'il gardait. Sans `PassLib::cancel()`, qui émet un avoir
		Pass::model()->update($ePass, ['status' => Pass::CANCELED, 'canceledAt' => '2026-12-05 10:00:00']);

		$undone = SimultaneousDatabaseFixture::play(
			fn() => DeliveryLib::undo($eDelivery),
			fn(string $query) => (
				str_starts_with($query, 'UPDATE ') and
				str_contains($query, '`'.Delivery::model()->getTable().'`')
			),
			fn() => $this->playNeighbor(fn() => $this->credit($eCustomerNeighbor, 20.0))
		);

		$this->assertTrue($undone, 'la livraison se remet à livrer');
		$this->assertEquals(['2026-12-10', Delivery::PLANNED], $this->readDelivery($ePass, 1));
		$this->assertEquals([10.0, 10.0, \selling\Sale::PARTIAL_PAID], $this->readSettled($ePassNeighbor), 'la part du voisin est réglée');

	}

	/** Joue `$gesture` dans une transaction qui a déjà lu : sa vue, fixée ici, ignore ce qu'un autre valide ensuite. */
	private function playInOldView(Pass $ePass, \Closure $gesture): void {

		Pass::model()->beginTransaction();

			// La première lecture simple fixe la vue
			$this->readSettled($ePass);

			$gesture();

		Pass::model()->commit();

	}

	/**
	 * Le geste de l'autre personne, que rien ne doit faire attendre. Un verrou de la première l'arrête au bout de
	 * `SimultaneousDatabaseFixture::LOCK_WAIT` secondes, et le cas échoue par une assertion : l'erreur de MySQL se lirait
	 * comme la gêne d'un autre test lancé au même moment. Le débit qui suit un crédit ne lève pas
	 * (`PassLib::debitWalletCollection()`) : arrêté, il laisse la part du voisin due, que le cas relit.
	 */
	private function playNeighbor(\Closure $gesture): void {

		$waited = FALSE;

		try {
			$gesture();
		} catch(\Exception $exception) {

			if(str_contains($exception->getMessage(), 'Lock wait timeout exceeded') === FALSE) {
				throw $exception;
			}

			$waited = TRUE;

		}

		$this->assertFalse($waited, 'l\'autre personne n\'attend aucun verrou de la première');

	}

	/**
	 * Le premier débit de l'abonnement, son dû déjà lu et ses verrous pris, juste avant l'insertion du règlement : le verrou
	 * de l'abonnement que `\payment\PaymentTransactionLib::acceptAmountAdded()` reprend.
	 *
	 * L'insertion elle-même se fait sous `\payment\PaymentTransactionLib::withoutRecalculate()`, un état du processus que
	 * l'autre personne partagerait : son règlement ne changerait pas l'état de sa vente.
	 */
	private function isDebitReady(Pass $ePass): \Closure {

		$mPayment = \payment\Payment::model();
		$read = FALSE;

		return function(string $query) use($ePass, $mPayment, &$read): bool {

			$read = ($read or (
				str_contains($query, ' FROM `'.$mPayment->getDatabase().'`.`'.$mPayment->getTable().'`') and
				preg_match('/\b'.$ePass['sale']['id'].'\b/', $query) === 1
			));

			return ($read and $this->isLock($query, Pass::model()));

		};

	}

	/** Joue `$code` dans un autre processus, sous la structure et la personne du test, et rend sa connexion dans `$connection`. */
	private function startConnected(string $code, ?int &$connection): \TestProgram {

		$program = $this->startLime('\user\ConnectionLib::setOnline(\user\UserLib::getById('.(int)\user\ConnectionLib::getOnline()['id'].'));
			\pass\PassSetting::$structures = ['.(int)$this->eStructure['id'].'];
			\structure\StructureLib::connectDatabase(\structure\StructureLib::getById('.(int)$this->eStructure['id'].'), migrate: FALSE);
			fwrite(STDOUT, \pass\Pass::model()->pdo()->query("SELECT CONNECTION_ID()")->fetchColumn()."\n");
			'.$code);

		$connection = (int)$program->readLine();

		return $program;

	}

	/** Un autre test du poste peut retenir le programme avant, sur une ligne qu'ils partagent : cette attente passe. */
	private function assertBlocked(int $connection, \Closure $isExpected, string $label): void {

		$query = $this->waitBlockedQuery(Pass::model(), $connection, isExpected: $isExpected);

		$this->assertTrue(($query !== NULL and $isExpected($query)), $label.', dernière requête arrêtée : '.var_export($query, TRUE));

	}

	/** @return array{0: float, 1: float, 2: ?string} Le réglé de la souscription, le solde du client et l'état de la vente. */
	private function readSettled(Pass $ePass): array {

		$paid = \payment\Payment::model()
			->select(['id', 'amountIncludingVat'])
			->whereSale($ePass['sale'])
			->whereStatus(\payment\Payment::PAID)
			->getCollection()
			->sum('amountIncludingVat');

		$eCustomer = \selling\Customer::model()
			->select(['wallet'])
			->whereId($ePass['customer'])
			->get();

		$eSale = \selling\Sale::model()
			->select(['paymentStatus'])
			->whereId($ePass['sale'])
			->get();

		return [round($paid, 2), $eCustomer['wallet'], $eSale['paymentStatus']];

	}

	/**
	 * La vente porte ce que disent ses règlements en base : leur montant, la date du dernier, et une dernière signature qui
	 * les compte tous, celle que `\selling\SaleLib::controlSignatures()` recalcule. Son état se lit par `readSettled()`.
	 */
	private function assertSaleFollowsPayments(Pass $ePass, float $amount): void {

		$eSale = \selling\SaleLib::getById($ePass['sale']['id']);
		$cPayment = \payment\PaymentTransactionLib::getAll($eSale);

		$this->assertEquals($amount, round($cPayment->sum('amountIncludingVat'), 2), 'témoin : les règlements font '.$amount.' €');
		$this->assertEquals($amount, $eSale['paymentAmount'], 'la vente porte le montant de ses règlements');
		$this->assertEquals(max($cPayment->getColumn('paidAt')), $eSale['paidAt'], 'la vente porte la date de son dernier règlement');

		$data = \securing\Signature::model()
			->whereSource(\securing\Signature::SALE)
			->whereReference($eSale['id'])
			->sort(['id' => SORT_DESC])
			->getValue('data');

		$this->assertEquals(serialize(\selling\SaleLib::getSignatureData($eSale)), $data, 'la dernière signature est celle de la vente et de ses règlements en base');

	}

	private function countSignatures(Pass $ePass): int {

		return \securing\Signature::model()
			->whereSource(\securing\Signature::SALE)
			->whereReference($ePass['sale']['id'])
			->count();

	}

	/** Le contrôle des signatures (`\selling\SaleLib::controlSignatures()`), qui écrit ce qu'il trouve, passe la vente sans rien signaler. */
	private function assertControlSilent(Pass $ePass): void {

		ob_start();

		try {
			\selling\SaleLib::controlSignatures($this->eStructure, $ePass['sale']);
		} finally {
			$output = ob_get_clean();
		}

		$this->assertTrue(str_contains($output, '1 verified'), 'témoin : la vente est contrôlée : '.$output);
		$this->assertFalse(str_contains($output, '* Sale'), 'le contrôle des signatures ne signale rien : '.$output);

	}

	/** Le code du même crédit que `credit()`, pour un autre processus (`startConnected()`). */
	private function getCreditCode(\selling\Customer $eCustomer, float $amount): string {

		return '$eCustomer = \selling\CustomerLib::getById('.(int)$eCustomer['id'].');
			\payment\WalletLib::create(new \payment\Wallet([
				"customer" => $eCustomer,
				"structure" => $eCustomer["structure"],
				"source" => \payment\Wallet::IN_MANUAL,
				"amount" => '.var_export($amount, TRUE).',
				"description" => '.var_export(self::DECOR, TRUE).',
				"createdAt" => \Clock::datetime()
			]));';

	}

	/** Un crédit de la cagnotte, comme le menu « Créditer » l'écrit, qui règle les parts dues. */
	private function credit(\selling\Customer $eCustomer, float $amount): void {

		// Sans build(), qui vérifierait le montant et le libellé du formulaire, que le décor fixe lui-même
		\payment\WalletLib::create(new \payment\Wallet([
			'customer' => $eCustomer,
			'structure' => $eCustomer['structure'],
			'source' => \payment\Wallet::IN_MANUAL,
			'amount' => $amount,
			'description' => self::DECOR,
			'createdAt' => \Clock::datetime(),
		]));

	}

	private function done(Pass $ePass): bool {
		return DeliveryLib::done($this->getDelivery($ePass, 1));
	}

	/** Un abonnement dont la première livraison est faite et la part pas encore réglée, la cagnotte ne la couvrant pas. */
	private function subscribeOwing(\selling\Customer $eCustomer): Pass {

		$ePass = $this->subscribe($this->eOffer, $eCustomer);
		$this->setDone($ePass, 1);

		return $ePass;

	}

	/** Un abonnement de deux livraisons faites, à 20 € chacune, sans aucun règlement : les deux parts soldent sa vente. */
	private function subscribeTwoParts(\selling\Customer $eCustomer): Pass {

		$ePass = $this->subscribe($this->eOffer, $eCustomer, array_slice(self::DATES, 0, 2));
		$this->setDone($ePass, 1);
		$this->setDone($ePass, 2);

		return $ePass;

	}

	/**
	 * L'abonnement du client, sa première part réglée et la deuxième due, et celui d'un voisin dont la première livraison
	 * reste à faire, souscrit juste après, ou juste avant (`$neighborFirst`).
	 *
	 * @return array{0: Pass, 1: Pass}
	 */
	private function subscribeSecondPart(\selling\Customer $eCustomer, bool $neighborFirst = FALSE): array {

		[$ePass, $ePassNeighbor] = $this->createBetweenSettled(function() use($eCustomer, $neighborFirst): array {

			if($neighborFirst) {
				$ePassNeighbor = $this->subscribePlanned($this->eOffer, $this->eCustomer);
				$ePass = $this->subscribeOwing($eCustomer);
			} else {
				$ePass = $this->subscribeOwing($eCustomer);
				$ePassNeighbor = $this->subscribePlanned($this->eOffer, $this->eCustomer);
			}

			return [$ePass, $ePassNeighbor];

		});

		$this->credit($eCustomer, self::PART);

		$this->assertEquals([10.0, 0.0, \selling\Sale::PARTIAL_PAID], $this->readSettled($ePass), 'témoin : la première part est réglée');

		$this->setDone($ePass, 2);

		return [$ePass, $ePassNeighbor];

	}

	/**
	 * L'abonnement du client, qui attend sa première part (`subscribeOwing()`), et celui d'un voisin qui souscrit juste après,
	 * ses livraisons restant à écrire (`createDeliveries()`).
	 *
	 * Un troisième les suit, et l'intervalle où s'insèrent les livraisons du voisin s'arrête à lui. Au bout de l'index, commun
	 * à toutes les structures, un test lancé au même moment pourrait le tenir et faire attendre le voisin.
	 *
	 * @return array{0: Pass, 1: Pass}
	 */
	private function subscribeBeforeNeighbor(\selling\Customer $eCustomer): array {

		return $this->createBetweenSettled(function() use($eCustomer): array {

			$ePass = $this->subscribeOwing($eCustomer);
			$ePassNeighbor = $this->createPassAlone($this->eOffer, sale: ['paymentStatus' => NULL]);

			$this->subscribe($this->eOffer, $this->eCustomer);

			return [$ePass, $ePassNeighbor];

		});

	}

	/**
	 * Un abonnement dont la première livraison reste à faire, sa vente créée d'avance comme par « Créer les ventes » :
	 * « Marquer livrée » ne tire alors aucun numéro de document.
	 */
	private function subscribePlanned(Offer $eOffer, \selling\Customer $eCustomer): Pass {

		$ePass = $this->subscribe($eOffer, $eCustomer);

		$eSale = $this->createSale([
			'structure' => $eOffer['structure'],
			'customer' => $eCustomer,
			'profile' => \selling\Sale::PASS,
			'preparationStatus' => \selling\Sale::CONFIRMED,
			'priceIncludingVat' => self::PART,
			'priceExcludingVat' => self::PART,
		]);

		$this->addItem($eSale, self::PART);

		Delivery::model()->update($this->getDelivery($ePass, 1), ['sale' => $eSale]);

		return $ePass;

	}

	/** Une souscription réglée par la cagnotte, sans aucun règlement : sa vente n'a pas d'état de paiement. */
	private function subscribe(Offer $eOffer, \selling\Customer $eCustomer, array $dates = self::DATES): Pass {

		$ePass = $this->createPass($eOffer, $dates, ['customer' => $eCustomer, 'paymentStatus' => NULL]);

		$this->addItem($ePass['sale'], self::PRICE);

		return $ePass;

	}

	/** L'article d'une vente du décor, dont la signature recalcule le prix. */
	private function addItem(\selling\Sale $eSale, float $price): void {

		// Sans le Lib, qui recalculerait la vente : build() n'aurait à vérifier que ces valeurs, toutes du décor
		$eItem = new \selling\Item([
			'structure' => $eSale['structure'],
			'sale' => $eSale,
			'customer' => $eSale['customer'],
			'name' => self::DECOR,
			'profile' => $eSale['profile'],
			'type' => $eSale['type'],
			'status' => $eSale['preparationStatus'],
			'nature' => \selling\Item::SERVICE,
			'organic' => \product\Product::NO,
			'qualities' => new \Set(),
			'unitPrice' => $price,
			'number' => 1.0,
			'price' => $price,
			'netPriceIncludingVat' => $price,
			'netPriceExcludingVat' => $price,
			'vatRate' => 0.0,
			'vatCode' => \selling\Item::E,
			'deliveredAt' => $eSale['deliveredAt'],
		]);

		\selling\Item::model()->insert($eItem);

	}

	/**
	 * Ce que rend `$create`, ses ventes placées entre deux ventes réglées. Un intervalle de l'index des règlements s'arrête à
	 * elles : il couvre les ventes du cas, sans bloquer un test lancé au même moment ni en dépendre.
	 */
	private function createBetweenSettled(\Closure $create): mixed {

		$this->createSettledSale($this->eCustomer, 1.0, 1.0);
		$created = $create();
		$this->createSettledSale($this->eCustomer, 1.0, 1.0);

		return $created;

	}

	/** Une vente à `$price`, réglée de `$paid` par un virement. */
	private function createSettledSale(\selling\Customer $eCustomer, float $price, float $paid): \selling\Sale {

		$eSale = $this->createSale([
			'customer' => $eCustomer,
			'preparationStatus' => \selling\Sale::DELIVERED,
			'paymentStatus' => ($paid > $price) ? \selling\Sale::OVERPAID : \selling\Sale::PAID,
			'paymentAmount' => $paid,
			'paidAt' => \Clock::date(),
			'priceIncludingVat' => $price,
			'priceExcludingVat' => $price,
		]);

		$eMethod = \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::TRANSFER);

		// Sans le Lib, qui recalculerait et signerait la vente : build() n'aurait à vérifier que ces valeurs, toutes du décor
		$ePayment = new \payment\Payment([
			'source' => \payment\Payment::SALE,
			'structure' => $this->eStructure,
			'customer' => $eCustomer,
			'sale' => $eSale,
			'amountIncludingVat' => $paid,
			'method' => $eMethod,
			'methodName' => $eMethod['name'],
			'status' => \payment\Payment::PAID,
			'paidAt' => \Clock::date(),
		]);

		\payment\Payment::model()->insert($ePayment);

		return $eSale;

	}

}
?>
