<?php
namespace invoicing;

/**
 * Une facture reçue que la structure a approuvée en partie n'est pas importée pour son total : elle saisit elle-même
 * l'écriture de la part approuvée. La règle s'écrit en SQL (`InvoicingLib::whereApprovedPartially()`,
 * `whereNotApprovedPartially()`) et sur un élément (`Invoicing::isApprovedPartially()`) : chaque cas compare les deux à la
 * réponse attendue, écrite à la main.
 *
 * Avant le 2026-12-28, seul le statut du moment la retenait : un paiement transmis ou un encaissement la rendait
 * importable.
 *
 * Lancement : dev/test package=invoicing file=ApprovedPartially
 */
class ApprovedPartiallyTest extends ApprovedPartiallyFixtureTest {

	private function createPurchase(array $properties = []): Invoicing {
		return $this->createInvoicingIn(120.00, 20.0, $properties);
	}

	/** Ce que la plateforme a enregistré : la dernière approbation l'emporte tant que la facture vit, quoi qu'il arrive ensuite. */
	public function testRecorded(): void {

		foreach(self::EXCLUDED as $case => $statusCodes) {
			$this->assertApprovedPartially(TRUE, $this->addEvents($this->createPurchase(), $statusCodes), $case);
		}

		foreach(self::INCLUDED + self::getDeadCases() as $case => $statusCodes) {
			$this->assertApprovedPartially(FALSE, $this->addEvents($this->createPurchase(), $statusCodes), $case);
		}

		$this->assertApprovedPartially(TRUE, $this->addEvents($this->createPurchase(), [InvoicingSetting::STATUS_APPROVED, InvoicingSetting::STATUS_APPROVED_PARTIALLY]), 'approuvée en entier puis en partie');
		$this->assertApprovedPartially(FALSE, $this->addEvents($this->createPurchase(), [InvoicingSetting::STATUS_APPROVED, InvoicingSetting::STATUS_PAYMENT_SENT]), 'approuvée en entier puis paiement transmis');

		// Suspendue puis complétée, la facture n'a pas été approuvée autrement
		$completed = [InvoicingSetting::STATUS_APPROVED_PARTIALLY, InvoicingSetting::STATUS_SUSPENDED, InvoicingSetting::STATUS_COMPLETED];
		$this->assertApprovedPartially(TRUE, $this->addEvents($this->createPurchase(), $completed), 'approuvée en partie, suspendue, complétée');
		$this->assertApprovedPartially(FALSE, $this->addEvents($this->createPurchase(), [InvoicingSetting::STATUS_APPROVED_PARTIALLY, InvoicingSetting::STATUS_COMPLETED, InvoicingSetting::STATUS_APPROVED]), 'approuvée en partie, complétée, approuvée en entier');

		$eInvoicing = $this->createPurchase();
		$this->addEvent($eInvoicing, InvoicingSetting::STATUS_APPROVED_PARTIALLY, ['createdAt' => '2026-12-12 10:00:00']);
		$this->addEvent($eInvoicing, InvoicingSetting::STATUS_COMPLETED, ['createdAt' => '2026-12-11 10:00:00']);
		$this->assertApprovedPartially(TRUE, $eInvoicing, 'complétée avant l\'approbation partielle, et reçue après elle');

		// Reçues dans le désordre : la date de la plateforme décide, et non l'ordre d'arrivée
		$eInvoicing = $this->createPurchase();
		$this->addEvent($eInvoicing, InvoicingSetting::STATUS_APPROVED, ['createdAt' => '2026-12-12 10:00:00']);
		$this->addEvent($eInvoicing, InvoicingSetting::STATUS_APPROVED_PARTIALLY, ['createdAt' => '2026-12-11 10:00:00']);
		$this->assertApprovedPartially(FALSE, $eInvoicing, 'la partielle arrivée après l\'entière qui la suit');

		// Au même instant, le rang de la plateforme départage
		foreach([[TRUE, 1, 2], [FALSE, 2, 1]] as [$expected, $rankApproved, $rankPartially]) {

			$eInvoicing = $this->createPurchase();
			$base = $this->getRank(1000 + 10 * (int)$expected);
			$this->addEvent($eInvoicing, InvoicingSetting::STATUS_APPROVED, ['createdAt' => '2026-12-11 10:00:00', 'partnerId' => $base + $rankApproved]);
			$this->addEvent($eInvoicing, InvoicingSetting::STATUS_APPROVED_PARTIALLY, ['createdAt' => '2026-12-11 10:00:00', 'partnerId' => $base + $rankPartially]);
			$this->assertApprovedPartially($expected, $eInvoicing, 'deux approbations au même instant, la partielle au rang '.$rankPartially);

		}

	}

	/** Ce que la file garde : une approbation décidée compte jusqu'à sa relecture de la plateforme, sauf abandonnée. */
	public function testOutgoing(): void {

		$partially = InvoicingSetting::STATUS_APPROVED_PARTIALLY;
		$approved = InvoicingSetting::STATUS_APPROVED;

		foreach([
			OutgoingEvent::WAITING => TRUE,
			OutgoingEvent::FAILED => TRUE,
			OutgoingEvent::SENDING => TRUE,
			OutgoingEvent::ABANDONED => FALSE,
			OutgoingEvent::IGNORED => FALSE,
		] as $status => $expected) {

			$eInvoicing = $this->createPurchase();
			$this->addOutgoing($eInvoicing, $partially, $status);
			$this->assertApprovedPartially($expected, $eInvoicing, 'partielle en file, '.$status);

		}

		// Un autre statut en file n'est pas une approbation
		$eInvoicing = $this->createPurchase();
		$this->addOutgoing($eInvoicing, InvoicingSetting::STATUS_PAYMENT_SENT, OutgoingEvent::WAITING);
		$this->assertApprovedPartially(FALSE, $eInvoicing, 'paiement transmis en file');

		// Envoyée, elle porte l'identifiant que la plateforme lui a donné
		$eInvoicing = $this->createPurchase();
		$this->addEvent($eInvoicing, $approved, ['partnerId' => $this->getRank(2001)]);
		$this->addOutgoing($eInvoicing, $partially, OutgoingEvent::SENT, ['superpdpEventId' => $this->getRank(2002)]);
		$this->assertApprovedPartially(TRUE, $eInvoicing, 'partielle envoyée après une entière, pas encore relue');

		$this->addEvent($eInvoicing, $partially, ['partnerId' => $this->getRank(2002)]);
		$this->assertApprovedPartially(TRUE, $eInvoicing, 'partielle envoyée et relue');

		$this->addEvent($eInvoicing, $approved, ['partnerId' => $this->getRank(2003)]);
		$this->assertApprovedPartially(FALSE, $eInvoicing, 'partielle envoyée et relue, puis entière');

		// Un envoi dont le processus est mort n'a pas d'identifiant et reste SENDING : son heure de départ le compare
		$eInvoicing = $this->createPurchase();
		$this->addOutgoing($eInvoicing, $partially, OutgoingEvent::SENDING, ['lastTriedAt' => '2026-12-10 10:00:00']);
		$this->assertApprovedPartially(TRUE, $eInvoicing, 'partielle laissée en cours d\'envoi il y a dix jours');

		$this->addEvent($eInvoicing, $approved, ['createdAt' => '2026-12-09 10:00:00']);
		$this->assertApprovedPartially(TRUE, $eInvoicing, 'laissée en cours d\'envoi, une entière d\'avant son départ');

		$this->addEvent($eInvoicing, $approved, ['createdAt' => '2026-12-11 10:00:00']);
		$this->assertApprovedPartially(FALSE, $eInvoicing, 'laissée en cours d\'envoi, une entière d\'après son départ');

		// Aucun chemin du produit ne laisse un envoi sans heure de départ : il compte comme en cours
		$eInvoicing = $this->addEvents($this->createPurchase(), [$approved]);
		$this->addOutgoing($eInvoicing, $partially, OutgoingEvent::SENDING, ['lastTriedAt' => NULL]);
		$this->assertApprovedPartially(TRUE, $eInvoicing, 'partielle en cours d\'envoi sans heure de départ, après une entière relue');

		// L'approbation entière compte de la même façon, et la dernière de la file l'emporte
		$eInvoicing = $this->addEvents($this->createPurchase(), [$partially]);
		$eOutgoingEvent = $this->addOutgoing($eInvoicing, $approved, OutgoingEvent::WAITING);
		$this->assertApprovedPartially(FALSE, $eInvoicing, 'partielle relue, entière en file');

		OutgoingEvent::model()->update($eOutgoingEvent, ['status' => OutgoingEvent::ABANDONED]);
		$this->assertApprovedPartially(TRUE, $eInvoicing, 'partielle relue, entière abandonnée');

		// Un refus ne compte qu'une fois enregistré
		foreach(self::REFUSALS as $case => $status) {
			$this->assertApprovedPartially($status !== OutgoingEvent::SENT, $this->addRefusal($this->createPurchase(), $status), $case);
		}

		$eInvoicing = $this->createPurchase();
		$this->addOutgoing($eInvoicing, $partially, OutgoingEvent::WAITING);
		$this->addOutgoing($eInvoicing, InvoicingSetting::STATUS_REFUSED, OutgoingEvent::WAITING);
		$this->assertApprovedPartially(TRUE, $eInvoicing, 'partielle et refus en file');

		// Morte avant que la partielle ne parte, la facture n'est plus approuvée en partie
		foreach(InvoicingSetting::DEAD_STATUSES as $statusCode) {
			$eInvoicing = $this->createPurchase();
			$this->addOutgoing($eInvoicing, $partially, OutgoingEvent::WAITING);
			$this->addEvent($eInvoicing, $statusCode);
			$this->assertApprovedPartially(FALSE, $eInvoicing, 'partielle en file, puis '.$statusCode.' enregistré');
		}

		$eInvoicing = $this->createPurchase();
		$this->addOutgoing($eInvoicing, $approved, OutgoingEvent::SENDING);
		$this->addOutgoing($eInvoicing, $partially, OutgoingEvent::WAITING);
		$this->assertApprovedPartially(TRUE, $eInvoicing, 'deux approbations en file, la partielle décidée en dernier');

	}

	/** Seul un achat que rien n'a encore écrit est retenu, le rôle décidant et non le sens de l'échange. */
	public function testOnlyPurchasesNotImported(): void {

		$statusCodes = [InvoicingSetting::STATUS_APPROVED_PARTIALLY];

		$this->assertApprovedPartially(FALSE, $this->addEvents($this->createPurchase(['accountingHash' => $this->getHash()]), $statusCodes), 'achat déjà importé');
		$this->assertApprovedPartially(FALSE, $this->addEvents($this->createPurchase(['direction' => Invoicing::OUT]), $statusCodes), 'vente');
		$this->assertApprovedPartially(FALSE, $this->addEvents($this->createPurchase(['type' => 389]), $statusCodes), 'autofacture reçue, une vente');
		$this->assertApprovedPartially(TRUE, $this->addEvents($this->createPurchase(['direction' => Invoicing::OUT, 'type' => 389]), $statusCodes), 'autofacture émise, un achat');

		// Citée par une autre requête, la condition juge la facture citée et non celle du dehors
		$eInvoicing = $this->addEvents($this->createPurchase(), $statusCodes);

		foreach([[$eInvoicing, 0, 'approuvée en partie'], [$this->createPurchase(), 1, 'sans décision']] as [$eInvoicingCited, $expected, $case]) {

			$cited = InvoicingLib::whereNotApprovedPartially(new InvoicingModel())
				->whereId(new \Sql($eInvoicingCited['id']))
				->existsSql('t');

			$this->assertEquals($expected, new InvoicingModel()->whereId($eInvoicing['id'])->where($cited)->count(), $case.', citée par une requête sur une autre facture');

		}

		// L'approbation d'une facture ne déborde pas sur sa voisine
		$eInvoicing = $this->createPurchase();
		$this->addEvents($this->createPurchase(), $statusCodes);
		$this->assertApprovedPartially(FALSE, $eInvoicing, 'la voisine d\'une facture approuvée en partie');

	}

	/**
	 * Un règlement importé libère l'achat, un règlement qui ne l'est pas le laisse retenu. Les règlements de toutes les
	 * structures vivent dans la base commune, où une autre a une facture de même identifiant : le sien ne compte pas.
	 */
	public function testPaymentImported(): void {

		$eInvoicing = $this->addEvents($this->createPurchase(['paymentAmount' => 60.0]), [InvoicingSetting::STATUS_APPROVED_PARTIALLY]);
		$ePayment = $this->createPaymentOnInvoicing($eInvoicing, 60.00, $this->createCashflowOnBankAccount(\bank\Cashflow::DEBIT, 60.00, 'Virement fournisseur du décor'));

		$this->assertApprovedPartially(TRUE, $eInvoicing, 'un règlement pas encore importé');

		// Sans l'import, que `ApprovedPartiallyImportTest` joue : seule l'empreinte est lue ici
		\payment\Payment::model()->update($ePayment, ['accountingHash' => $this->getHash()]);
		$this->assertApprovedPartially(FALSE, $eInvoicing, 'un règlement importé');

		\payment\Payment::model()->update($ePayment, ['structure' => new \structure\Structure(['id' => \structure\FixtureLib::F2])]);
		$this->assertApprovedPartially(TRUE, $eInvoicing, 'le règlement importé d\'une autre structure');

	}

	/** La fiche propose de saisir l'écriture tant que l'import ne la passe pas, y compris une fois la facture payée. */
	public function testWarning(): void {

		$eStructureConnected = \structure\Structure::getConnected();
		\structure\Structure::setConnected($this->getStructureAccounting());

		try {

			$isWarned = fn(Invoicing $eInvoicing) => str_contains(
				new InvoicingUi()->getAccountingWarning($this->read($eInvoicing)),
				'/journal/operation:create?structure='.$this->eStructure['id'].'&document='.urlencode($eInvoicing['number'])
			);

			foreach(self::EXCLUDED as $case => $statusCodes) {
				$this->assertTrue($isWarned($this->addEvents($this->createPurchase(), $statusCodes)), $case.' : le lien de saisie est là');
			}

			foreach(self::getDeadCases() as $case => $statusCodes) {
				$this->assertFalse($isWarned($this->addEvents($this->createPurchase(), $statusCodes)), $case.' : rien à saisir');
			}

			// En file, le refus tait la fiche sans lever la retenue ; abandonné, la facture reste approuvée en partie
			foreach(self::REFUSALS as $case => $status) {
				$this->assertEquals($status === OutgoingEvent::ABANDONED, $isWarned($this->addRefusal($this->createPurchase(), $status)), $case.' : le lien de saisie');
			}

			foreach(self::INCLUDED as $case => $statusCodes) {
				$this->assertFalse($isWarned($this->addEvents($this->createPurchase(), $statusCodes)), $case.' : aucun lien de saisie');
			}

			$this->assertFalse($isWarned($this->addEvents($this->createPurchase(['direction' => Invoicing::OUT]), [InvoicingSetting::STATUS_APPROVED_PARTIALLY])), 'une vente entre pour son montant');
			$this->assertFalse($isWarned($this->addEvents($this->createPurchase(['accountingHash' => $this->getHash()]), [InvoicingSetting::STATUS_APPROVED_PARTIALLY])), 'une facture importée a ses écritures');

		} finally {
			\structure\Structure::setConnected($eStructureConnected);
		}

	}

}
?>
