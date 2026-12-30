<?php
namespace pass;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';
require_once __DIR__.'/CardProviderFixture.php';

/**
 * Deux gestes faits au même instant sur le même abonnement, ou sur la même offre : celui qui attend un verrou se juge sur
 * ce que l'autre a validé, et n'écrit rien par-dessus. Chaque cas joue le premier geste sur une connexion et l'autre, en
 * entier, sur une seconde, à l'endroit où le premier attendrait (`SimultaneousDatabaseFixture::play()`).
 *
 * Non joués, le décor ne tirant aucun numéro de document (`SimultaneousFixtureTest`) : une résiliation ou une annulation
 * hors cagnotte, qui émettent une facture ou un avoir. L'annulation du cas de l'échéance écrit la livraison et l'échéance
 * par les Lib qu'elle appelle, sans son avoir. Deux règlements d'une même vente sont dans `PaymentSimultaneousTest`.
 *
 * Lancement : dev/test package=pass file=SimultaneousGestures
 */
class SimultaneousGesturesTest extends SimultaneousFixtureTest {

	use \structure\PageReplayFixture;

	const DECOR = 'Décor SimultaneousGestures';

	/** « Décaler » qui attend derrière « Résilier » : la livraison d'un abonnement résilié ne bouge plus. */
	public function testMoveDuringCancel(): void {

		$ePass = $this->createPass($this->createOffer(['paymentMode' => Offer::WALLET]));

		$eDelivery = $this->getDelivery($ePass, 1);
		$eDelivery['date'] = '2026-12-17';

		$moved = SimultaneousDatabaseFixture::play(
			fn() => DeliveryLib::move($eDelivery),
			fn(string $query) => $this->isLock($query, Pass::model()),
			fn() => $this->cancelAfter($ePass, 1)
		);

		$this->assertFalse($moved, 'l\'abonnement est résilié : refusé');
		$this->assertEquals([['2026-12-10', Delivery::PLANNED], ['2026-12-17', Delivery::CANCELED]], [$this->readDelivery($ePass, 1), $this->readDelivery($ePass, 2)], 'la livraison gardée reste à sa date');

	}

	/**
	 * « Remettre à livrer » qui attend derrière l'annulation de la seule autre livraison à faire, l'abonnement suivant déjà
	 * pris : la livraison faite reste faite, elle rouvrirait l'abonnement à côté de celui qui le suit.
	 */
	public function testUndoDuringCancel(): void {

		$eOffer = $this->createOffer(['paymentMode' => Offer::WALLET]);

		$ePass = $this->createPass($eOffer, ['2026-12-10', '2026-12-17']);
		$this->createPass($eOffer, ['2026-12-24', '2026-12-31']);

		$this->setClock('2026-12-11 10:00:00');

		$eDelivery = $this->setDone($ePass, 1);

		$undone = SimultaneousDatabaseFixture::play(
			fn() => DeliveryLib::undo($eDelivery),
			fn(string $query) => $this->isLock($query, \selling\Customer::model()),
			fn() => $this->assertTrue(DeliveryLib::cancel($this->getDelivery($ePass, 2)), 'témoin : l\'autre livraison est annulée')
		);

		$this->assertFalse($undone, 'c\'est maintenant la seule livraison d\'un abonnement renouvelé : refusé');
		$this->assertEquals([['2026-12-10', Delivery::DONE], ['2026-12-17', Delivery::CANCELED]], [$this->readDelivery($ePass, 1), $this->readDelivery($ePass, 2)], 'elle reste faite');
		$this->assertEquals(Pass::CLOSED, PassLib::getById($ePass['id'])['status'], 'et l\'abonnement terminé');

	}

	/** « Remettre à livrer » qui attend derrière la cagnotte qu'on désactive : la part ne se redébiterait plus, refusé. */
	public function testUndoDuringWalletDisabled(): void {

		$ePass = $this->createPass($this->createOffer(['paymentMode' => Offer::WALLET]));

		$this->setClock('2026-12-11 10:00:00');

		$eDelivery = $this->setDone($ePass, 1);

		$undone = SimultaneousDatabaseFixture::play(
			fn() => DeliveryLib::undo($eDelivery),
			fn(string $query) => $this->isLock($query, \selling\Customer::model()),
			// Sans `\payment\WalletLib::disable()`, qui couperait la cagnotte de la structure si aucune autre fiche n'en a
			fn() => \selling\Customer::model()->update($this->eCustomer, ['wallet' => NULL])
		);

		$this->assertFalse($undone, 'la cagnotte est désactivée : refusé');
		$this->assertEquals('undo.wallet', $eDelivery->getUndoRefusal(), 'et la fiche le dit');
		$this->assertEquals(['2026-12-10', Delivery::DONE], $this->readDelivery($ePass, 1), 'elle reste faite');

	}

	/** Fermer une date pendant qu'un de ses abonnés se résilie : la livraison qu'il garde reste où elle est. */
	public function testCloseDateDuringCancel(): void {

		$eOffer = $this->createOffer(['paymentMode' => Offer::WALLET]);
		$ePass = $this->createPass($eOffer);

		$closed = SimultaneousDatabaseFixture::play(
			fn() => DeliveryLib::closeDate($this->getOffers($eOffer), '2026-12-10'),
			fn(string $query) => $this->isLock($query, Pass::model()),
			fn() => $this->cancelAfter($ePass, 1)
		);

		$this->assertTrue($closed, 'la date se ferme');
		$this->assertEquals(['2026-12-10'], $this->loadOffer($eOffer)['closedDates']);
		$this->assertEquals(['2026-12-10', Delivery::PLANNED], $this->readDelivery($ePass, 1), 'la livraison du résilié ne se reporte pas');

	}

	/** Rouvrir une date pendant qu'un abonné reporté se résilie : sa livraison ne revient pas, et ne retient plus la date. */
	public function testReopenDateDuringCancel(): void {

		$eOffer = $this->createOffer(['paymentMode' => Offer::WALLET, 'closedDates' => ['2026-12-10']]);
		$ePass = $this->createPass($eOffer);

		// Reportée par la fermeture du 10, comme `DeliveryLib::closeDate()` l'écrit
		Delivery::model()->update($this->getDelivery($ePass, 1), ['date' => '2026-12-17', 'dateClosed' => '2026-12-10']);

		$reopened = SimultaneousDatabaseFixture::play(
			fn() => DeliveryLib::reopenDate($this->loadOffer($eOffer), '2026-12-10'),
			fn(string $query) => $this->isLock($query, Pass::model()),
			fn() => $this->cancelAfter($ePass, 1)
		);

		$this->assertTrue($reopened, 'la date se rouvre');
		$this->assertEquals(NULL, $this->loadOffer($eOffer)['closedDates']);
		$this->assertEquals(['2026-12-17', Delivery::PLANNED], $this->readDelivery($ePass, 1), 'la livraison du résilié reste où elle est');
		$this->assertEquals(NULL, $this->getDelivery($ePass, 1)['dateClosed'], 'sans retenir la date rouverte');

	}

	/** Fermer une date pour deux offres pendant que la seconde prend un abonné : sa livraison se reporte comme les autres. */
	public function testCloseDateDuringSubscription(): void {

		$eOfferFirst = $this->createOffer();
		$eOfferSecond = $this->createOffer();

		$ePassFirst = $this->createPass($eOfferFirst);
		$ePassSecond = new Pass();

		$closed = SimultaneousDatabaseFixture::play(
			fn() => DeliveryLib::closeDate($this->getOffers($eOfferFirst, $eOfferSecond), '2026-12-10'),
			fn(string $query) => $this->findLock([$query], $eOfferSecond) !== NULL,
			function() use($eOfferSecond, &$ePassSecond): void {
				$ePassSecond = $this->createPass($eOfferSecond);
			}
		);

		$this->assertTrue($closed, 'la date se ferme');
		$this->assertEquals(['2026-12-17', Delivery::PLANNED], $this->readDelivery($ePassFirst, 1), 'témoin : l\'abonné d\'avant est reporté');
		$this->assertEquals(['2026-12-17', Delivery::PLANNED], $this->readDelivery($ePassSecond, 1), 'celui ajouté entre-temps aussi');
		$this->assertEquals('2026-12-17', $this->getPayment($ePassSecond)['dueAt'], 'avec son échéance');

	}

	/** Fermer une date pendant que la première livraison d'un abonné s'annule : l'échéance suit celle qui reste. */
	public function testCloseDateDuringFirstCanceled(): void {

		$eOffer = $this->createOffer();
		$ePass = $this->createPass($eOffer);

		$closed = SimultaneousDatabaseFixture::play(
			fn() => DeliveryLib::closeDate($this->getOffers($eOffer), '2026-12-17'),
			fn(string $query) => $this->isLock($query, Pass::model()),
			function() use($ePass): void {

				$eDeliveryCanceled = $this->getDelivery($ePass, 1);

				// Les écritures de `DeliveryLib::cancel()` sur la livraison et l'échéance, sans l'avoir
				DeliveryLib::cancelPlanned($eDeliveryCanceled, new \selling\Sale());
				PaymentLib::followFirstDelivery($eDeliveryCanceled['pass']);

				$this->assertEquals('2026-12-17', $this->getPayment($ePass)['dueAt'], 'témoin : l\'échéance passe au 17 avec l\'annulation du 10');

			}
		);

		$this->assertTrue($closed, 'la date se ferme');
		$this->assertEquals([['2026-12-10', Delivery::CANCELED], ['2026-12-24', Delivery::PLANNED]], [$this->readDelivery($ePass, 1), $this->readDelivery($ePass, 2)], 'la livraison du 17 passe au 24');
		$this->assertEquals('2026-12-24', $this->getPayment($ePass)['dueAt'], 'la première livraison est maintenant celle du 24');

	}

	/**
	 * « Marquer livrée » qui attend derrière « Décaler » : la livraison garde sa nouvelle date, avec sa vente et son échéance,
	 * et la fiche dit pourquoi elle n'est pas marquée, à une date à venir comme au jour même.
	 */
	public function testDoneDuringMove(): void {

		foreach([
			'2026-12-10 10:00:00' => 'Delivery::future',
			'2026-12-17 10:00:00' => 'Delivery::selection',
		] as $now => $refusal) {

			$this->setClock($now);

			$ePass = $this->createPass($this->createOffer());

			// La vente née de « Créer les ventes », sans numéro
			$eSale = $this->createSale([
				'profile' => \selling\Sale::PASS,
				'preparationStatus' => \selling\Sale::CONFIRMED,
				'deliveredAt' => '2026-12-10',
				'priceIncludingVat' => 10.0,
				'priceExcludingVat' => 10.0,
			]);

			Delivery::model()->update($this->getDelivery($ePass, 1), ['sale' => $eSale]);

			$eDelivery = $this->getDelivery($ePass, 1);
			$eDelivery['date'] = '2026-12-17';

			$thrown = SimultaneousDatabaseFixture::play(
				fn() => $this->replayPage('pass/delivery', 'doDone', 'POST', \user\ConnectionLib::getOnline(), ['id' => (string)$eDelivery['id']]),
				fn(string $query) => $this->isLock($query, Pass::model()),
				fn() => $this->assertTrue(DeliveryLib::move($eDelivery), $now.', témoin : la livraison est décalée')
			);

			$this->assertTrue($thrown instanceof \FailAction and $thrown->getFailWatch()->has($refusal), $now.' : '.$this->describeThrown($thrown));
			$this->assertEquals(['2026-12-17', Delivery::PLANNED], $this->readDelivery($ePass, 1), $now.' : elle reste à livrer, à sa nouvelle date');

			$eSale = \selling\SaleLib::getById($eSale['id']);

			$this->assertEquals(['2026-12-17', \selling\Sale::CONFIRMED], [$eSale['deliveredAt'], $eSale['preparationStatus']], $now.' : sa vente avec elle');
			$this->assertEquals('2026-12-17', $this->getPayment($ePass)['dueAt'], $now.' : et son échéance');

		}

	}

	/** Deux « Décaler » vers la même date libre d'un rythme : le second est refusé, deux livraisons n'y tombent pas ensemble. */
	public function testMoveDuringMove(): void {

		$ePass = $this->createPass($this->createOffer(['frequency' => Offer::W1, 'weekday' => 4, 'dates' => NULL]));

		$eDelivery = $this->getDelivery($ePass, 1);
		$eDelivery['date'] = '2027-01-07';

		$eDeliveryOther = $this->getDelivery($ePass, 2);
		$eDeliveryOther['date'] = '2027-01-07';

		$moved = SimultaneousDatabaseFixture::play(
			fn() => DeliveryLib::move($eDelivery),
			fn(string $query) => $this->isLock($query, Offer::model()),
			fn() => $this->assertTrue(DeliveryLib::move($eDeliveryOther), 'témoin : la première prend la date')
		);

		$this->assertFalse($moved, 'la date est prise : refusé');
		$this->assertEquals([['2026-12-10', Delivery::PLANNED], ['2027-01-07', Delivery::PLANNED]], [$this->readDelivery($ePass, 1), $this->readDelivery($ePass, 2)]);

	}

	/** Une livraison décalée entre les lectures d'une relance et sa réservation : la relance ne part pas à l'ancienne date. */
	public function testRemindDuringMove(): void {

		$this->setClock('2026-12-11 10:00:00');

		$ePass = $this->createPass($this->createOffer());

		$eDelivery = $this->getDelivery($ePass, 1);
		$eDelivery['date'] = '2026-12-17';

		$refusals = $this->remind(
			$ePass,
			fn(string $query) => (
				str_starts_with($query, 'UPDATE ') and
				str_contains($query, '`'.Payment::model()->getTable().'`') and
				str_contains($query, 'remindedAt')
			),
			fn() => $this->assertTrue(DeliveryLib::move($eDelivery), 'témoin : la livraison est décalée')
		);

		$this->assertEquals(['Payment::noReminder'], $refusals, 'l\'échéance n\'est plus due');

		$ePayment = $this->getPayment($ePass);
		$this->assertEquals(['2026-12-17', NULL], [$ePayment['dueAt'], $ePayment['remindedAt']], 'et la nouvelle date n\'est pas notée comme relancée');

	}

	/** Une relance qui attend derrière « Ne sera pas payé » : elle ne réclame plus rien. */
	public function testRemindDuringNeverPaid(): void {

		$this->setClock('2026-12-11 10:00:00');

		$ePass = $this->createPass($this->createOffer());

		$refusals = $this->remind(
			$ePass,
			fn(string $query) => $this->isLock($query, \selling\Sale::model()),
			function() use($ePass): void {

				\payment\PaymentTransactionLib::updateNeverPaid(\selling\SaleLib::getById($ePass['sale']['id']));

				$this->assertTrue(PassLib::getById($ePass['id'])->isNeverPaid(), 'témoin : la souscription ne sera pas payée');

			}
		);

		$this->assertEquals(['Payment::noReminder'], $refusals, 'l\'abonnement ne sera pas payé');
		$this->assertEquals(NULL, $this->getPayment($ePass)['remindedAt'], 'aucune relance notée');

	}

	/** Les livraisons d'une offre modifiées pendant qu'une de ses dates se ferme : la date reste fermée. */
	public function testUpdateOfferDuringCloseDate(): void {

		$eOffer = $this->createOffer();

		$dates = [...self::DATES, '2027-01-07'];

		$eOfferUpdate = $this->loadOffer($eOffer);
		$eOfferUpdate['dates'] = $dates;
		$eOfferUpdate['deliveries'] = count($dates);

		SimultaneousDatabaseFixture::play(
			fn() => OfferLib::update($eOfferUpdate, ['type', 'deliveries', 'frequency', 'weekday', 'dates']),
			fn(string $query) => $this->isLock($query, Offer::model()),
			fn() => $this->assertTrue(DeliveryLib::closeDate($this->getOffers($eOffer), '2026-12-10'), 'témoin : la date se ferme')
		);

		$eOffer = $this->loadOffer($eOffer);

		$this->assertEquals([$dates, 5], [$eOffer['dates'], $eOffer['deliveries']], 'témoin : les livraisons changent');
		$this->assertEquals(['2026-12-10'], $eOffer['closedDates'], 'et la date reste fermée');

	}

	/** « Résilier », le client gardant ses livraisons jusqu'à celle de rang `$position`. */
	private function cancelAfter(Pass $ePass, int $position): void {

		$ePassCanceled = PassLib::getById($ePass['id']);
		$ePassCanceled['canceledReason'] = NULL;
		$ePassCanceled['cancelEnd'] = $this->getDelivery($ePass, $position)['id'];

		$this->assertTrue(PassLib::cancel($ePassCanceled), 'témoin : l\'abonnement est résilié');

		$ePassCanceled = PassLib::getById($ePass['id']);
		$this->assertEquals([Pass::ACTIVE, TRUE], [$ePassCanceled['status'], $ePassCanceled['canceledAt'] !== NULL], 'témoin : résilié à une livraison à venir');

	}

	/**
	 * Les refus de la relance de l'échéance, `$other` joué pendant elle. Aucun appel ne part chez le prestataire de carte.
	 *
	 * @return string[]
	 */
	private function remind(Pass $ePass, \Closure $match, \Closure $other): array {

		$ePayment = $this->getPayment($ePass);

		CardProviderFixture::install();

		try {
			SimultaneousDatabaseFixture::play(fn() => PaymentLib::remind($ePayment), $match, $other);
		} catch(\FailAction $action) {
			return array_column($action->getFailWatch()->get(), 1);
		} finally {
			CardProviderFixture::uninstall();
		}

		return [];

	}

	private function getOffers(Offer ...$offers): \Collection {

		$cOffer = new \Collection();

		foreach($offers as $eOffer) {
			$cOffer[$eOffer['id']] = $this->loadOffer($eOffer);
		}

		return $cOffer;

	}

	private function getPayment(Pass $ePass): Payment {
		return PaymentLib::getByPass($ePass)->first();
	}

}
?>
