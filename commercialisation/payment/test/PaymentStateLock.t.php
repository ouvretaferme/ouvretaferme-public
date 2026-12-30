<?php
namespace payment;

require_once __DIR__.'/../../../base/structure/test/StructureConnectionFixture.php';
require_once __DIR__.'/../../selling/test/DecorLockFixture.php';

/**
 * Ce que tient une écriture de règlements pendant qu'une autre personne en écrit aussi.
 *
 * Sur la même vente, un règlement noté entre-temps n'est jamais remplacé sans que la personne le voie : l'empreinte
 * relue sous verrou (`PaymentTransactionLib::getState()`) a changé, et l'enregistrement se refuse. Sur deux ventes
 * voisines sans règlement, personne n'attend personne : une lecture verrouillante par la vente tiendrait
 * l'intervalle de l'index où se rangent les règlements de toutes les ventes voisines, de n'importe quelle structure,
 * et deux premiers règlements simultanés s'interbloqueraient.
 *
 * Un avoir remboursé à la main et une vente que la cagnotte règle en partie suivent la même règle : ils ne tiennent que
 * leurs propres règlements, et voient toujours ce que l'autre personne vient de noter, demande de remboursement en ligne
 * comprise (`OnlineRefundLib::excludeRequested()`, `WalletLib::debitSale()`). La facturation, l'envoi d'une facture
 * électronique et un changement de client aussi, qui déplacent des règlements (`PaymentTransactionLib::hasPaymentForUpdate()`).
 * La fin d'une vente de caisse les retire par leur identifiant (`PaymentMarketLib::clean()`).
 *
 * L'autre personne est une seconde connexion, à laquelle on donne une seconde d'attente, et un second processus pour les
 * deux règlements simultanés. Le règlement que note la seconde connexion est celui d'une troisième vente du décor, qu'elle
 * déplace : pour l'index de la vente, une insertion. Le décor est validé en base, l'autre personne ne voyant rien d'une
 * transaction de test, et s'efface après chaque cas.
 *
 * Le client et les ventes s'écrivent sans numéro de document. Le compteur est une ligne de la structure, que se partagent
 * tous les tests lancés au même moment : l'avancer les fait attendre, et le ramener en arrière leur redonne un numéro
 * déjà pris. Chaque règlement payé signe en revanche sa vente, celui de `setUp()` compris : le verrou des décors validés
 * (`\selling\DecorLockFixture`) couvre donc le cas entier.
 *
 * Lancement : dev/test package=payment file=PaymentStateLock
 */
class PaymentStateLockTest extends \Test {

	use \structure\StructureConnectionFixture;
	use \selling\DecorLockFixture;

	/** Le nom du client du décor, qui reconnait ce qu'une passe interrompue a laissé. */
	const CUSTOMER = 'Décor PaymentStateLock';

	/** Le code MySQL de « Lock wait timeout exceeded ». */
	const LOCK_WAIT_TIMEOUT = 1205;

	// En secondes, le temps qu'une écriture se retente pendant qu'un autre test tient le même intervalle de l'index
	const WAIT = 15;

	private \structure\Structure $eStructure;

	private \selling\Customer $eCustomer;
	private \selling\Sale $eSale;
	private \selling\Sale $eSaleNeighbor;
	private Payment $ePaymentElsewhere;

	public function init(): void {

		$this->eStructure = \structure\StructureLib::getById(\structure\FixtureLib::F1);

	}

	public function setUp(): void {

		\user\ConnectionLib::setOnline(\user\UserLib::getById(\user\UserSetting::$apiUserId));

		$this->openStructure($this->eStructure);

		$this->eCustomer = new \selling\Customer();

		$this->takeDecorLock();

		// Ce qu'une passe interrompue a laissé, quel que soit son âge : sous le verrou, aucune autre n'est en cours
		$this->clean(\selling\Customer::model()
			->select(['id'])
			->whereStructure($this->eStructure)
			->whereLastName(self::CUSTOMER)
			->getCollection());

		// Sans le Lib, qui tire un numéro de document : build() n'aurait à vérifier que ces valeurs, toutes du décor
		$this->eCustomer = new \selling\Customer([
			'structure' => $this->eStructure,
			'type' => \selling\Customer::PRIVATE,
			'destination' => \selling\Customer::INDIVIDUAL,
			'firstName' => 'Client',
			'lastName' => self::CUSTOMER,
			'name' => 'Client '.self::CUSTOMER,
			'invoiceCountry' => new \user\Country(['id' => 75]),
			'deliveryCountry' => new \user\Country(['id' => 75])
		]);

		\selling\Customer::model()->insert($this->eCustomer);

		$this->eSale = $this->createSale();
		$this->eSaleNeighbor = $this->createSale();

		$eSaleElsewhere = $this->createSale();

		PaymentTransactionLib::replaceCollection($eSaleElsewhere, new \Collection([$this->getPayment(4.0)]));

		$this->ePaymentElsewhere = PaymentTransactionLib::getAll($eSaleElsewhere)->first();

	}

	public function tearDown(): void {

		try {

			if(Payment::model()->inTransaction()) {
				Payment::model()->rollBack();
			}

			if($this->eCustomer->notEmpty()) {
				$this->clean(new \Collection([$this->eCustomer]));
			}

		} finally {
			$this->releaseDecorLock();
		}

		\user\ConnectionLib::setOnline(new \user\User());

	}

	/** Le premier règlement d'une vente ne fait attendre aucune vente voisine. */
	public function testNeighborSaleIsNotHeld(): void {

		$this->assertEquals(NULL, $this->noteConcurrently($this->eSaleNeighbor), 'témoin : sans geste en cours, l\'autre personne note son règlement');

		$waits = [];

		// L'autre personne écrit au moment où le remplacement a pris ses verrous et n'a encore rien inséré
		$cPayment = new class([$this->getPayment(10.0)]) extends \Collection {

			public ?\Closure $onWrite = NULL;

			public function rewind(): void {

				if($this->onWrite !== NULL and Payment::model()->inCallerTransaction()) {
					($this->onWrite)();
				}

				parent::rewind();

			}

		};

		$cPayment->onWrite = function() use(&$waits) {
			$waits[] = $this->noteConcurrently($this->eSaleNeighbor);
		};

		$fw = new \FailWatch();
		PaymentTransactionLib::replaceCollection($this->eSale, $cPayment, state: PaymentTransactionLib::getState($this->eSale));

		$this->assertTrue($fw->ok(), 'le règlement s\'enregistre : '.json_encode($fw->get()));
		$this->assertTrue($waits !== [], 'témoin : l\'autre personne a écrit pendant le remplacement');
		$this->assertEquals([NULL], array_values(array_unique($waits)), 'le remplacement ne tient pas la vente voisine');
		$this->assertEquals([10.0], PaymentTransactionLib::getAll($this->eSale)->getColumn('amountIncludingVat'));

	}

	/** Le règlement lu sous verrou ne change plus jusqu'à la fin du geste, et lui seul est tenu. */
	public function testPaymentReadUnderLockIsHeld(): void {

		$eSaleElsewhere = $this->ePaymentElsewhere['sale'];
		$sql = 'UPDATE '.$this->getTable().' SET status = status WHERE id = '.(int)$this->ePaymentElsewhere['id'];

		$this->assertEquals(NULL, $this->writeConcurrently($sql), 'témoin : sans geste en cours, le règlement s\'écrit d\'une autre connexion');

		$state = $this->hold(function() use($eSaleElsewhere, $sql): string {

			$state = PaymentTransactionLib::getState($eSaleElsewhere, forUpdate: TRUE);

			$this->assertEquals(self::LOCK_WAIT_TIMEOUT, $this->writeConcurrently($sql), 'le règlement lu sous verrou est tenu');

			return $state;

		});

		$this->assertEquals(PaymentTransactionLib::getState($eSaleElsewhere), $state, 'l\'empreinte est la même avec ou sans verrou');
		$this->assertDiffer(PaymentTransactionLib::getState($this->eSale), $state, 'et n\'est pas celle d\'une vente sans règlement');

	}

	/** Un règlement noté entre l'ouverture et l'enregistrement : le second enregistrement se refuse et le garde. */
	public function testPaymentNotedMeanwhileIsKept(): void {

		$state = PaymentTransactionLib::getState($this->eSale);

		$this->assertEquals(NULL, $this->noteConcurrently($this->eSale, rollBack: FALSE));

		$fw = new \FailWatch();
		PaymentTransactionLib::replaceCollection($this->eSale, new \Collection([$this->getPayment(10.0)]), state: $state);

		$this->assertKept($fw);

		// Le même envoi passe une fois l'empreinte relue : c'est elle qui refusait
		$fw = new \FailWatch();
		PaymentTransactionLib::replaceCollection($this->eSale, new \Collection([$this->getPayment(10.0)]), state: PaymentTransactionLib::getState($this->eSale));

		$this->assertTrue($fw->ok(), 'le même envoi passe sur l\'empreinte du moment : '.json_encode($fw->get()));
		$this->assertEquals([10.0], PaymentTransactionLib::getAll($this->eSale)->getColumn('amountIncludingVat'));

	}

	/**
	 * Le même geste dans une transaction ouverte avant lui, qui a déjà lu les règlements (`\ApiRoute::writeRoute()`) :
	 * sa vue ignore ce qui se valide ensuite, et seule une lecture verrouillante le voit.
	 */
	public function testPaymentNotedMeanwhileIsKeptInsideATransaction(): void {

		Payment::model()->beginTransaction();

			$state = PaymentTransactionLib::getState($this->eSale);

			$this->assertEquals(NULL, $this->noteConcurrently($this->eSale, rollBack: FALSE));
			$this->assertEquals($state, PaymentTransactionLib::getState($this->eSale), 'témoin : la vue de la transaction ignore le règlement noté ailleurs');

			$fw = new \FailWatch();
			PaymentTransactionLib::replaceCollection($this->eSale, new \Collection([$this->getPayment(10.0)]), state: $state);

		Payment::model()->commit();

		$this->assertKept($fw);

	}

	/**
	 * Deux règlements notés au même instant sur la même vente : le remplacement attend la création en cours, puis la voit
	 * et se refuse. La création est tenue entre son insertion et le recalcul de la vente, le moment où le règlement
	 * s'écrit sans que la vente ait encore changé.
	 */
	public function testSimultaneousPaymentsOnTheSameSale(): void {

		$code = '\user\ConnectionLib::setOnline(\user\UserLib::getById('.(int)\user\UserSetting::$apiUserId.'));
			$eSale = \selling\SaleLib::getById('.(int)$this->eSale['id'].');
			$eSale["structure"] = \structure\StructureLib::getById('.(int)$this->eStructure['id'].');
			\structure\StructureLib::connectDatabase($eSale["structure"], migrate: FALSE);
			fwrite(STDOUT, \payment\Payment::model()->pdo()->query("SELECT CONNECTION_ID()")->fetchColumn()."\n");
			$fw = new \FailWatch();
			\payment\PaymentTransactionLib::replaceCollection($eSale, new \Collection([new \payment\Payment([
				"method" => \payment\MethodLib::getByFqn($eSale["structure"], \payment\MethodLib::CASH),
				"amountIncludingVat" => 10.0,
				"status" => \payment\Payment::PAID,
				"paidAt" => \Clock::date()
			])]), state: '.var_export(PaymentTransactionLib::getState($this->eSale), TRUE).');
			fwrite(STDOUT, $fw->has("Payment::concurrent") ? "concurrent" : "saved");';

		$program = NULL;

		try {

			Payment::model()->beginTransaction();

			PaymentTransactionLib::withoutRecalculate(fn() => PaymentTransactionLib::createForTransaction($this->eSale, $this->getPayment(6.0)));

			$program = $this->startLime($code);
			$connection = (int)$program->readLine();

			$this->assertTrue($connection > 0, 'le second processus démarre');

			$this->assertBlocked(
				$connection,
				fn(string $query) => preg_match('/`sellingSale` AS `m1` WHERE \(\(`id` = '.(int)$this->eSale['id'].'\)\) LIMIT 1 FOR\sUPDATE$/', $query) === 1,
				'le remplacement attend la vente que la création tient'
			);

			Payment::model()->commit();

			$result = $program->finish();

			$this->assertEquals(0, $result['code'], 'le remplacement va au bout : '.$result['errors']);

			$this->assertEquals('concurrent', $result['output'], 'et se refuse');
			$this->assertEquals([6.0], PaymentTransactionLib::getAll($this->eSale)->getColumn('amountIncludingVat'), 'le règlement de la création reste, seul');

		} finally {

			// Arrêté avant que la vente soit rendue : il la prendrait, et écrirait derrière le retrait du décor
			$program?->stop();

			if(Payment::model()->inTransaction()) {
				Payment::model()->rollBack();
			}

		}

	}

	/** Un avoir relu avant son remboursement ne fait attendre aucun avoir voisin, et reste tenu lui-même. */
	public function testNeighborCreditNoteIsNotHeld(): void {

		$eSale = $this->createCreditNote();
		$eSaleNeighbor = $this->createCreditNote();

		$sql = 'UPDATE '.$this->getTable(\selling\Sale::model()).' SET paymentStatus = paymentStatus WHERE id = '.(int)$eSale['id'];

		foreach([FALSE, TRUE] as $viewBefore) {

			$label = $viewBefore ? 'vue fixée avant' : 'première lecture';

			$this->hold(function() use($eSale, $eSaleNeighbor, $sql, $viewBefore, $label): void {

				if($viewBefore) {
					PaymentTransactionLib::getAll($eSale);
				}

				$this->assertEquals([$eSale['id']], $this->excludeRequested($eSale), $label.' : l\'avoir se rembourse');
				$this->assertEquals(self::LOCK_WAIT_TIMEOUT, $this->writeConcurrently($sql), $label.' : l\'avoir est tenu');
				$this->assertEquals(NULL, $this->noteConcurrently($eSaleNeighbor), $label.' : l\'avoir voisin se rembourse au même instant');

			});

		}

	}

	/**
	 * Une demande de remboursement en ligne posée entre l'ouverture de la transaction et le verrou : la vue de la
	 * transaction l'ignore, et l'avoir serait remboursé deux fois.
	 */
	public function testRefundRequestedMeanwhileIsSeen(): void {

		$eSale = $this->createCreditNote();

		$this->hold(function() use($eSale): void {

			$this->assertTrue(PaymentTransactionLib::getAll($eSale)->empty(), 'témoin : aucun règlement à l\'ouverture');

			$this->requestRefund($eSale);

			$this->assertTrue(PaymentTransactionLib::getAll($eSale)->empty(), 'témoin : la vue de la transaction ignore la demande');

			$this->assertEquals([], $this->excludeRequested($eSale), 'la demande est vue');
			$this->assertEquals([], $this->excludeRequested($eSale, pendingOnly: TRUE), 'et attend encore le prestataire');

		});

		$this->assertEquals([-8.0], PaymentTransactionLib::getAll($eSale)->getColumn('amountIncludingVat'), 'la demande reste seule');

	}

	/** Un avoir remboursé en ligne puis facturé : sa vente n'a plus de statut de règlement, et la demande est toujours vue. */
	public function testRefundRequestedBeforeInvoiceIsSeen(): void {

		$eSale = $this->createCreditNote();

		$this->requestRefund($eSale);

		// Ce que la facturation laisse : le règlement passe à la facture en gardant sa vente, qui perd son statut
		Payment::model()
			->whereSale($eSale)
			->update(['source' => Payment::INVOICE, 'status' => Payment::PAID, 'paidAt' => \Clock::date()]);

		\selling\Sale::model()->update($eSale, ['paymentStatus' => NULL]);

		$this->hold(function() use($eSale): void {

			$this->assertEquals([], $this->excludeRequested($eSale), 'la demande acceptée est vue');
			$this->assertEquals([$eSale['id']], $this->excludeRequested($eSale, pendingOnly: TRUE), 'et n\'attend plus le prestataire');

		});

	}

	/** Deux avoirs remboursés au même instant : chacun a relu le sien avant que l'autre n'écrive, et les deux s'enregistrent. */
	public function testSimultaneousRefundsOfTwoCreditNotes(): void {

		$eSale = $this->createCreditNote();
		$eSaleNeighbor = $this->createCreditNote();

		$this->hold(function() use($eSale, $eSaleNeighbor): void {

			$this->assertEquals([$eSale['id']], $this->excludeRequested($eSale));

			$this->playElsewhere($eSaleNeighbor, '\payment\PaymentTransactionLib::addCollection($eSale, new \Collection([$getPayment(-8.0)]));');

			PaymentTransactionLib::addCollection($eSale, new \Collection([$this->getPayment(-8.0)]));

		}, rollBack: FALSE);

		$this->assertEquals([-8.0], PaymentTransactionLib::getAll($eSale)->getColumn('amountIncludingVat'));
		$this->assertEquals([-8.0], PaymentTransactionLib::getAll($eSaleNeighbor)->getColumn('amountIncludingVat'));

	}

	/** Une vente que la cagnotte règle en partie ne fait attendre aucune vente voisine. */
	public function testNeighborSaleIsNotHeldByWallet(): void {

		$this->creditWallet();

		$this->hold(function(): void {

			$this->assertTrue(WalletLib::debitSale($this->eSale, 5.0), 'la cagnotte règle une part');
			$this->assertEquals(NULL, $this->noteConcurrently($this->eSaleNeighbor), 'la vente voisine se règle au même instant');

		});

	}

	/** Un règlement noté entre l'ouverture de la transaction et le débit compte dans ce que la cagnotte peut encore régler. */
	public function testPaymentNotedMeanwhileBoundsWallet(): void {

		$this->creditWallet();

		$this->hold(function(): void {

			$this->assertTrue(PaymentTransactionLib::getAll($this->eSale)->empty(), 'témoin : aucun règlement à l\'ouverture');

			$this->playElsewhere($this->eSale, '\payment\PaymentTransactionLib::addCollection($eSale, new \Collection([$getPayment(28.0)]));');

			$this->assertTrue(PaymentTransactionLib::getAll($this->eSale)->empty(), 'témoin : la vue de la transaction ignore le règlement noté ailleurs');

			$this->assertFalse(WalletLib::debitSale($this->eSale, 5.0), 'il ne reste que 2 € à régler');
			$this->assertTrue(WalletLib::debitSale($this->eSale, 2.0), 'et la cagnotte les règle');

		});

	}

	/**
	 * Une vente réglée en partie reçoit un second règlement, puis un geste qui avait lu avant lui la recalcule : son montant
	 * réglé oublie ce règlement, comme après un rapprochement bancaire. La cagnotte compte les règlements, même ceux que sa
	 * propre transaction ignore, et non ce montant.
	 *
	 * Une vente de distribution de l'AMAP est ici une vente ordinaire, dont `\amap\SaleLib::debitWallet()` demande ce que le
	 * montant réglé laisse dû.
	 */
	public function testPaymentForgottenBySaleBoundsWallet(): void {

		$this->creditWallet();

		PaymentTransactionLib::addCollection($this->eSale, new \Collection([$this->getPayment(15.0)]));

		$this->hold(function(): void {

			$this->assertEquals([15.0], PaymentTransactionLib::getAll($this->eSale)->getColumn('amountIncludingVat'), 'témoin : un seul règlement à l\'ouverture');

			$this->playElsewhere($this->eSale, '$cPayment = \payment\PaymentTransactionLib::getAll($eSale);
				\payment\PaymentTransactionLib::addCollection($eSale, new \Collection([$getPayment(10.0)]));
				\payment\PaymentTransactionLib::recalculate(\selling\SaleLib::getById($eSale["id"]), $cPayment);');

			$eSaleLocked = \selling\Sale::model()
				->select(['paymentAmount'])
				->whereId($this->eSale)
				->getForUpdate();

			$this->assertEquals(15.0, $eSaleLocked['paymentAmount'], 'témoin : la vente oublie le second règlement');

			$this->assertFalse(WalletLib::debitSale($this->eSale, 15.0), 'la cagnotte ne règle pas les 15 € que la vente dit dus, il n\'en reste que 5');
			$this->assertTrue(WalletLib::debitSale($this->eSale, 5.0), 'et elle règle ces 5 €');

		});

	}

	/**
	 * Un geste qui a lu la vente, comme la banque ou la caisse avant de la verrouiller, la règle après une autre personne :
	 * sa transaction ignore ce règlement, et le montant réglé se relit une fois qu'elle est validée.
	 */
	public function testPaymentForgottenByTransactionIsRecounted(): void {

		$this->eSale = $this->addItem($this->eSale, 30.0);

		$pay = function(float $amount): void {
			PaymentTransactionLib::addCollection($this->eSale, new \Collection([$this->getPayment($amount)]));
		};

		$this->hold(function() use($pay): void {

			$this->assertTrue(PaymentTransactionLib::getAll($this->eSale)->empty(), 'témoin : aucun règlement à l\'ouverture');

			$this->playElsewhere($this->eSale, '\payment\PaymentTransactionLib::addCollection($eSale, new \Collection([$getPayment(20.0)]));');

			$pay(10.0);

			$this->assertEquals([\selling\Sale::PARTIAL_PAID, 10.0], $this->readPaid(), 'témoin : la transaction ne compte que son règlement');

		}, rollBack: FALSE);

		$this->assertEquals([10.0, 20.0], $this->readAmounts(), 'les deux règlements sont enregistrés');
		$this->assertEquals([\selling\Sale::PAID, 30.0], $this->readPaid(), 'et la vente les compte tous les deux');

	}

	private function readPaid(): array {

		$eSale = \selling\Sale::model()
			->select(['paymentStatus', 'paymentAmount'])
			->whereId($this->eSale)
			->get();

		return [$eSale['paymentStatus'], $eSale['paymentAmount']];

	}

	private function readAmounts(): array {

		$amounts = PaymentTransactionLib::getAll($this->eSale)->getColumn('amountIncludingVat');
		sort($amounts);

		return $amounts;

	}

	/** Facturer une vente sans règlement ne fait attendre aucune vente voisine, même dans une transaction déjà ouverte. */
	public function testNeighborSaleIsNotHeldByInvoice(): void {

		foreach([FALSE, TRUE] as $viewBefore) {

			$label = $viewBefore ? 'vue fixée avant' : 'première lecture';

			$this->hold(function() use($viewBefore, $label): void {

				if($viewBefore) {
					PaymentTransactionLib::getAll($this->eSale);
				}

				PaymentTransactionLib::associateFinalInvoice($this->createInvoice($this->eSale));
				$this->assertEquals(NULL, $this->noteConcurrently($this->eSaleNeighbor), $label.' : la vente voisine se règle pendant la facturation');

			});

		}

	}

	/** Envoyer la facture électronique d'une facture sans règlement, ou changer son client, ne fait attendre aucune facture voisine. */
	public function testNeighborInvoiceIsNotHeld(): void {

		$eInvoice = $this->createInvoice($this->eSale);
		$eInvoiceNeighbor = $this->createInvoice($this->eSaleNeighbor);

		foreach([
			'envoi' => fn() => PaymentTransactionLib::associateInvoicing(new \invoicing\Invoicing(['id' => 1, 'invoice' => $eInvoice])),
			'changement de client' => fn() => PaymentTransactionLib::updateCustomer($eInvoice, $this->eCustomer)
		] as $label => $callback) {

			$this->hold(function() use($label, $callback, $eInvoiceNeighbor): void {

				$callback();
				$this->assertEquals(NULL, $this->noteConcurrently($eInvoiceNeighbor), $label.' : la facture voisine se règle au même instant');

			});

		}

	}

	/** Un règlement noté depuis que la transaction a fixé sa vue passe sur la facture comme les autres. */
	public function testPaymentNotedMeanwhileFollowsItsInvoice(): void {

		$eSale = $this->addItem($this->eSale, 30.0);
		$customer = $this->eCustomer['id'];

		$this->hold(function() use($eSale, $customer): void {

			$this->assertTrue(PaymentTransactionLib::getAll($eSale)->empty(), 'témoin : aucun règlement à l\'ouverture');

			$this->payElsewhere($eSale);

			$this->assertTrue(PaymentTransactionLib::getAll($eSale)->empty(), 'témoin : la vue de la transaction ignore le règlement noté ailleurs');

			$eInvoice = $this->createInvoice($eSale);

			PaymentTransactionLib::associateFinalInvoice($eInvoice);
			$this->assertEquals([[Payment::INVOICE, $eInvoice['id'], NULL, $customer]], $this->readPayments($eSale), 'le règlement passe sur la facture');

			PaymentTransactionLib::associateInvoicing(new \invoicing\Invoicing(['id' => 1, 'invoice' => $eInvoice]));
			$this->assertEquals([[Payment::INVOICING, $eInvoice['id'], 1, $customer]], $this->readPayments($eSale), 'puis sur la facture électronique');

		});

	}

	/**
	 * Clore les règlements d'une facture électronique ne fait pas attendre celle qui porte le même numéro ailleurs : chaque
	 * structure numérote les siennes dans sa propre base, et les règlements de toutes se rangent dans le même index.
	 */
	public function testSameNumberElsewhereIsNotHeldByClosing(): void {

		PaymentTransactionLib::replaceCollection($this->eSale, new \Collection([$this->getPayment(4.0)]));

		$eInvoice = $this->createInvoice($this->eSale);
		PaymentTransactionLib::associateFinalInvoice($eInvoice);

		$eInvoicing = new \invoicing\Invoicing(['id' => 1, 'invoice' => $eInvoice]);

		$this->hold(function() use($eInvoice, $eInvoicing): void {

			PaymentTransactionLib::associateInvoicing($eInvoicing);
			$this->assertEquals(NULL, $this->noteConcurrently($eInvoicing), 'témoin : avant la clôture, l\'autre facture reçoit son règlement');

			PaymentTransactionLib::closeAll($eInvoicing);

			$this->assertEquals([TRUE], PaymentTransactionLib::getAll($eInvoice)->makeArray(fn(Payment $ePayment): bool => $ePayment['closed']), 'le règlement est clos');
			$this->assertEquals(NULL, $this->noteConcurrently($eInvoicing), 'et l\'autre facture reçoit toujours le sien');

		});

	}

	/** Changer le client d'une vente sans règlement ne fait attendre aucune vente voisine. */
	public function testNeighborSaleIsNotHeldByCustomer(): void {

		$this->hold(function(): void {

			PaymentTransactionLib::updateCustomer($this->eSale, $this->eCustomer);
			$this->assertEquals(NULL, $this->noteConcurrently($this->eSaleNeighbor), 'la vente voisine se règle pendant le changement de client');

		});

	}

	/** Un règlement noté depuis que la transaction a fixé sa vue change de client avec sa vente. */
	public function testPaymentNotedMeanwhileFollowsItsCustomer(): void {

		$eSale = $this->addItem($this->eSale, 30.0);

		$this->hold(function() use($eSale): void {

			$this->assertTrue(PaymentTransactionLib::getAll($eSale)->empty(), 'témoin : aucun règlement à l\'ouverture');

			$this->payElsewhere($eSale);
			PaymentTransactionLib::updateCustomer($eSale, new \selling\Customer());

			$this->assertEquals([[Payment::SALE, NULL, NULL, NULL]], $this->readPayments($eSale), 'le règlement tout juste noté n\'a plus l\'ancien client');

		});

	}

	/** Un règlement noté sur la facture depuis que la transaction a fixé sa vue suit la facture lui aussi. */
	public function testPaymentNotedMeanwhileOnTheInvoice(): void {

		$eSale = $this->addItem($this->eSale, 30.0);
		$eInvoice = $this->createInvoice($eSale);

		$this->hold(function() use($eSale, $eInvoice): void {

			$this->assertTrue(PaymentTransactionLib::getAll($eInvoice)->empty(), 'témoin : aucun règlement à l\'ouverture');

			$this->playElsewhere($eSale, '\payment\PaymentTransactionLib::addCollection(\selling\InvoiceLib::getById('.(int)$eInvoice['id'].'), new \Collection([$getPayment(4.0)]));');

			$this->assertTrue(PaymentTransactionLib::getAll($eInvoice)->empty(), 'témoin : la vue de la transaction ignore le règlement noté ailleurs');

			PaymentTransactionLib::updateCustomer($eInvoice, new \selling\Customer());
			PaymentTransactionLib::associateInvoicing(new \invoicing\Invoicing(['id' => 1, 'invoice' => $eInvoice]));

			$this->assertEquals([[Payment::INVOICING, $eInvoice['id'], 1, NULL]], $this->readPayments($eInvoice), 'le règlement change de client et passe sur la facture électronique');

		});

	}

	/** La fin d'une vente de caisse sans règlement ne fait attendre aucune vente voisine, et retire toujours les règlements à 0 €. */
	public function testCleanOfMarketSaleWithoutPayment(): void {

		$eSale = $this->createSale(['profile' => \selling\Sale::SALE_MARKET]);
		$eSaleNeighbor = $this->createSale(['profile' => \selling\Sale::SALE_MARKET]);

		$this->hold(function() use($eSale, $eSaleNeighbor): void {

			PaymentMarketLib::clean($eSale);
			$this->assertEquals(NULL, $this->noteConcurrently($eSaleNeighbor), 'la vente voisine se règle pendant que celle-ci se termine');

		});

		$this->hold(function() use($eSale): void {

			Payment::model()->update($this->ePaymentElsewhere, ['sale' => $eSale, 'amountIncludingVat' => 0.0]);

			PaymentMarketLib::clean($eSale);
			$this->assertEquals([], PaymentTransactionLib::getAll($eSale)->getIds(), 'le règlement à 0 € est retiré');

		});

	}

	/**
	 * La fin d'une vente de caisse réglée ne fait attendre aucune vente voisine non plus : elle retire son règlement sans
	 * montant et garde l'autre.
	 */
	public function testCleanOfMarketSaleWithPayment(): void {

		$eSale = $this->createSale(['profile' => \selling\Sale::SALE_MARKET]);
		$eSaleNeighbor = $this->createSale(['profile' => \selling\Sale::SALE_MARKET]);

		// Sans le Lib, qui signe la vente et refuse un règlement sans montant hors de la caisse
		foreach([5.0, NULL] as $amount) {

			$ePayment = new Payment([
				'structure' => $this->eStructure,
				'customer' => $this->eCustomer,
				'source' => Payment::SALE,
				'sale' => $eSale,
				'method' => MethodLib::getByFqn($this->eStructure, MethodLib::CASH),
				'methodName' => 'Espèces',
				'amountIncludingVat' => $amount,
				'status' => Payment::NOT_PAID
			]);

			Payment::model()->insert($ePayment);

		}

		$this->assertEquals(2, PaymentTransactionLib::getAll($eSale)->count(), 'témoin : la vente porte ses deux règlements');

		$this->hold(function() use($eSale, $eSaleNeighbor): void {

			PaymentMarketLib::clean($eSale);

			$this->assertEquals(NULL, $this->noteConcurrently($eSaleNeighbor), 'la vente voisine se règle pendant que celle-ci se termine');
			$this->assertEquals([5.0], PaymentTransactionLib::getAll($eSale)->makeArray(fn(Payment $ePayment): ?float => $ePayment['amountIncludingVat']), 'seul le règlement sans montant est retiré');

		});

	}

	/** Une facture finale de la vente, écrite sans le Lib, qui tire un numéro de document. */
	private function createInvoice(\selling\Sale $eSale): \selling\Invoice {

		$eInvoice = new \selling\Invoice([
			'structure' => $this->eStructure,
			'customer' => $this->eCustomer,
			'profile' => \selling\Invoice::FINAL,
			'sales' => [$eSale['id']],
			'taxes' => \selling\Invoice::INCLUDING,
			'hasVat' => TRUE,
			'nature' => \selling\Invoice::GOOD,
			// Validée en base, à la plus ancienne date de MySQL : plus récente, elle ferait refuser ou changer de jour la facture d'un autre test de la structure
			'date' => '1000-01-01',
			'status' => \selling\Invoice::CONFIRMED,
			'vatByRate' => [],
			'vat' => 0.0,
			'priceExcludingVat' => 30.0,
			'priceIncludingVat' => 30.0,
			'netPriceIncludingVat' => 30.0,
		]);

		\selling\Invoice::model()->insert($eInvoice);

		$eInvoice = \selling\InvoiceLib::getById($eInvoice['id']);
		$eInvoice['cSale'] = new \Collection([$eSale]);

		return $eInvoice;

	}

	/** L'autre personne règle 4 € de la vente, jusqu'au bout. */
	private function payElsewhere(\selling\Sale $eSale): void {
		$this->playElsewhere($eSale, '\payment\PaymentTransactionLib::addCollection($eSale, new \Collection([$getPayment(4.0)]));');
	}

	/** Ce que portent aujourd'hui les règlements du document : sous verrou, la lecture ignore la vue de la transaction. */
	private function readPayments(\selling\Sale|\selling\Invoice $e): array {

		return Payment::model()
			->select(['source', 'invoice', 'invoicing', 'customer'])
			->whereSale($e, if: $e instanceof \selling\Sale)
			->whereInvoice($e, if: $e instanceof \selling\Invoice)
			->option('for-update')
			->getCollection()
			->makeArray(fn(Payment $ePayment): array => [
				$ePayment['source'],
				$ePayment['invoice']['id'] ?? NULL,
				$ePayment['invoicing']['id'] ?? NULL,
				$ePayment['customer']['id'] ?? NULL
			]);

	}

	/** Rend les avoirs que la relecture sous verrou laisse rembourser. */
	private function excludeRequested(\selling\Sale $eSale, bool $pendingOnly = FALSE): array {

		return OnlineRefundLib::excludeRequested(new \Collection([$eSale]), $pendingOnly, lock: TRUE)->getIds();

	}

	/** L'autre personne demande le remboursement de l'avoir en ligne. */
	private function requestRefund(\selling\Sale $eSale): void {

		$code = '\payment\OnlineRefundLib::claim($eSale, \payment\Payment::REFUND_KEY_PREFIX.$eSale["id"]."-test");';

		// Sans prestataire, la demande s'écrit ici comme il la pose : sous le verrou de l'avoir
		if(OnlineRefundLib::getProvider() === NULL) {
			$code = '\selling\Sale::model()->beginTransaction();
				$eSaleLocked = \selling\Sale::model()->select(\selling\Sale::getSelection())->whereId($eSale)->getForUpdate();
				\payment\PaymentTransactionLib::createForTransaction($eSaleLocked, new \payment\Payment([
					"method" => \payment\MethodLib::getByFqn($eSale["structure"], \payment\MethodLib::ONLINE_CARD),
					"amountIncludingVat" => $eSaleLocked["priceIncludingVat"],
					"status" => \payment\Payment::NOT_PAID,
					"onlineCheckoutId" => \payment\Payment::REFUND_KEY_PREFIX.$eSale["id"]."-test"
				]));
				\selling\Sale::model()->commit();';
		}

		$this->playElsewhere($eSale, $code);

	}

	/**
	 * Joue `$code` sur `$eSale` dans un second processus, jusqu'au bout. Un verrou que ce test tient y échoue en quinze
	 * secondes, le temps qu'un autre test lancé au même moment rende celui de la signature des ventes de la structure.
	 */
	private function playElsewhere(\selling\Sale $eSale, string $code): void {

		$result = $this->runProgram([PHP_BINARY, LIME_DIRECTORY.'/framework/lime.php', '-e', LIME_ENV, '-r', '\user\ConnectionLib::setOnline(\user\UserLib::getById('.(int)\user\UserSetting::$apiUserId.'));
			$eSale = \selling\SaleLib::getById('.(int)$eSale['id'].');
			$eSale["structure"] = \structure\StructureLib::getById('.(int)$this->eStructure['id'].');
			\structure\StructureLib::connectDatabase($eSale["structure"], migrate: FALSE);
			\payment\Payment::model()->pdo()->exec("SET SESSION innodb_lock_wait_timeout = 15");
			$getPayment = fn(float $amount) => new \payment\Payment([
				"method" => \payment\MethodLib::getByFqn($eSale["structure"], \payment\MethodLib::CASH),
				"amountIncludingVat" => $amount,
				"status" => \payment\Payment::PAID,
				"paidAt" => \Clock::date()
			]);
			$fw = new \FailWatch();
			'.$code.'
			fwrite(STDOUT, $fw->ok() ? "written" : json_encode($fw->get()));'], getenv());

		$this->assertEquals(0, $result['code'], 'l\'autre personne va au bout : '.$result['errors']);
		$this->assertEquals('written', $result['output'], 'et son écriture est acceptée');

	}

	/** Une transaction de l'appelant, ouverte autour du geste et annulée sauf `$rollBack` à FALSE. */
	private function hold(\Closure $callback, bool $rollBack = TRUE): mixed {

		Payment::model()->beginTransaction();

			$result = $callback();

		if($rollBack) {
			Payment::model()->rollBack();
		} else {
			Payment::model()->commit();
		}

		return $result;

	}

	/** Un autre test du poste peut retenir le programme avant, sur une ligne qu'ils partagent : cette attente passe. */
	private function assertBlocked(int $connection, \Closure $isExpected, string $label): void {

		$query = $this->waitBlockedQuery(Payment::model(), $connection, isExpected: $isExpected);

		$this->assertTrue(($query !== NULL and $isExpected($query)), $label.', dernière requête arrêtée : '.var_export($query, TRUE));

	}

	private function assertKept(\FailWatch $fw): void {

		$this->assertTrue($fw->has('Payment::concurrent'), 'l\'enregistrement est refusé : '.json_encode($fw->get()));

		$cPayment = PaymentTransactionLib::getAll($this->eSale);

		$this->assertEquals([$this->ePaymentElsewhere['id']], $cPayment->getIds(), 'le règlement noté par l\'autre personne reste, seul');
		$this->assertEquals([4.0], $cPayment->getColumn('amountIncludingVat'), 'et garde son montant');

	}

	// ---- Décor

	/** Sans le Lib, qui tire un numéro de document : build() n'aurait à vérifier que ces valeurs, toutes du décor. */
	private function createSale(array $values = []): \selling\Sale {

		$eSale = new \selling\Sale($values + [
			'structure' => $this->eStructure,
			'profile' => \selling\Sale::SALE,
			'customer' => $this->eCustomer,
			'type' => \selling\Customer::PRIVATE,
			'taxes' => \selling\Sale::INCLUDING,
			'hasVat' => TRUE,
			'vatApplication' => \selling\Sale::NORMAL,
			'preparationStatus' => \selling\Sale::CONFIRMED,
			'deliveredAt' => \Clock::date(),
			'shop' => new \shop\Shop(),
			'shopDate' => new \shop\Date(),
		]);

		\selling\Sale::model()->insert($eSale);

		return \selling\SaleLib::getById($eSale['id']);

	}

	/** Un avoir livré, sans règlement, que `Sale::acceptOnlineRefund()` laisse rembourser en ligne. */
	private function createCreditNote(): \selling\Sale {

		return $this->addItem($this->createSale([
			'preparationStatus' => \selling\Sale::DELIVERED,
			'duplicateOf' => $this->eSale,
		]), -8.0);

	}

	/** 20 € de cagnotte au client du décor, et une vente de 30 € à régler. */
	private function creditWallet(): void {

		\selling\Customer::model()->update($this->eCustomer, ['wallet' => 20.0]);

		$this->eSale = $this->addItem($this->eSale, 30.0);

	}

	/** Le prix d'une vente se recalcule depuis ses articles à chaque règlement : il vient d'une prestation. */
	private function addItem(\selling\Sale $eSale, float $price): \selling\Sale {

		$fw = new \FailWatch();

		$cItem = \selling\ItemLib::buildFromInput($eSale, [
			'product' => [''], 'nature' => [\selling\Item::SERVICE], 'organic' => [\product\Product::NO], 'qualities' => [[]],
			'name' => ['Prestation'], 'packaging' => [''], 'locked' => [\selling\Item::PRICE], 'unit' => [''],
			'unitPrice' => [$price], 'unitPriceDiscount' => [''], 'number' => [1], 'price' => [''], 'vatRate' => [20.0],
		], TRUE);

		$this->assertTrue($fw->ok(), 'la prestation du décor se construit : '.json_encode($fw->get()));

		\selling\ItemLib::createCollection($eSale, $cItem);

		$eSale = \selling\SaleLib::getById($eSale['id']);

		$this->assertEquals($price, $eSale['priceIncludingVat'], 'la vente du décor porte le prix voulu');

		return $eSale;

	}

	private function getPayment(float $amount): Payment {

		return new Payment([
			'method' => MethodLib::getByFqn($this->eStructure, MethodLib::CASH),
			'amountIncludingVat' => $amount,
			'status' => Payment::PAID,
			'paidAt' => \Clock::date()
		]);

	}

	/**
	 * L'autre personne note un règlement sur la vente ou la facture, électronique comprise. Rend le code de l'attente dépassée, ou NULL si elle y
	 * parvient. Un autre test joué au même moment tient parfois le même intervalle de l'index : il le rend à la fin de sa
	 * transaction, celle de l'appelant jamais avant la sienne, et l'écriture se retente donc pendant `self::WAIT` secondes.
	 */
	private function noteConcurrently(\selling\Sale|\selling\Invoice|\invoicing\Invoicing $e, bool $rollBack = TRUE): ?int {

		$property = match($e::class) {
			\selling\Sale::class => 'sale',
			\selling\Invoice::class => 'invoice',
			\invoicing\Invoicing::class => 'invoicing'
		};

		$sql = 'UPDATE '.$this->getTable().' SET '.$property.' = '.(int)$e['id'].' WHERE id = '.(int)$this->ePaymentElsewhere['id'];
		$deadline = microtime(TRUE) + self::WAIT;

		do {
			$wait = $this->writeConcurrently($sql, $rollBack);
		} while($wait !== NULL and microtime(TRUE) < $deadline);

		return $wait;

	}

	/** Une écriture d'une autre connexion, avec une seconde d'attente, annulée sauf `$rollBack` à FALSE. */
	private function writeConcurrently(string $sql, bool $rollBack = TRUE): ?int {

		$database = new \Database('payment');
		$database->exec('SET SESSION innodb_lock_wait_timeout = 1');
		$database->beginTransaction();

		try {

			$database->exec($sql);

			if($rollBack) {
				$database->rollBack();
			} else {
				$database->commit();
			}

			return NULL;

		} catch(\Exception $exception) {

			$database->rollBack();

			if(str_contains($exception->getMessage(), 'Lock wait timeout exceeded') === FALSE) {
				throw $exception;
			}

			return self::LOCK_WAIT_TIMEOUT;

		}

	}

	private function getTable(?\ModuleModel $m = NULL): string {

		$m ??= Payment::model();

		return '`'.$m->getDatabase().'`.`'.$m->getTable().'`';

	}

	/** Retirés par le modèle : ni un règlement payé, ni l'historique d'une vente n'ont de suppression par leur Lib. */
	private function clean(\Collection $cCustomer): void {

		if($cCustomer->empty()) {
			return;
		}

		$cSale = \selling\Sale::model()
			->select(['id'])
			->whereStructure($this->eStructure)
			->whereCustomer('IN', $cCustomer)
			->getCollection();

		$cInvoice = \selling\Invoice::model()
			->select(['id'])
			->whereStructure($this->eStructure)
			->whereCustomer('IN', $cCustomer)
			->getCollection();

		if($cInvoice->notEmpty()) {
			\selling\History::model()->whereInvoice('IN', $cInvoice)->delete();
			Payment::model()->whereInvoice('IN', $cInvoice)->delete();
			\selling\Invoice::model()->whereId('IN', $cInvoice)->delete();
		}

		if($cSale->notEmpty()) {
			\selling\History::model()->whereSale('IN', $cSale)->delete();
			Payment::model()->whereSale('IN', $cSale)->delete();
			\selling\Item::model()->whereSale('IN', $cSale)->delete();
			\selling\Sale::model()->whereId('IN', $cSale)->delete();
		}

		\selling\Customer::model()->whereId('IN', $cCustomer)->delete();

	}

}
?>
