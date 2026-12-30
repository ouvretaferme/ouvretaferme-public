<?php
namespace amap;

/**
 * Les mots de l'argent dans les écrans de l'AMAP, justes pour qui les lit.
 *
 * 1. qui inscrit un tiers lit « sans adhésion à jour », et non « adhésion à régler », pour qui n'en a pas ou
 *    n'en a plus : son adhésion passée a pu être réglée ;
 * 2. l'adhérent lit qu'il recharge sa cagnotte, le producteur que l'adhérent la recharge ;
 * 3. une échéance dont la date est passée est « En retard » sur la souscription comme dans l'espace, et
 *    « À régler » le jour même et avant ;
 * 4. un rappel sans délai se dit « Désactivé » dans son champ, comme dans la liste des réglages ;
 * 5. un seul contrat qui repart se dit au singulier ;
 * 6. une souscription sans distribution à venir ne propose plus d'inviter un second adhérent ;
 * 7. la feuille de distribution dit d'un montant s'il est le solde d'une cagnotte ou une vente à régler ;
 * 8. à côté de ce qui manque à une cagnotte, son solde ne se dit que s'il en reste ou si les échéances en réservent une
 *    part : « Solde -9,20 € » et « Solde 0,00 € » répétaient le manque ;
 * 9. les cagnottes à qui il manque de quoi régler sont « À recharger », le mot de l'adhérent et de la feuille.
 *
 * Lancement : dev/test package=amap file=PaymentWords
 */
class PaymentWordsTest extends SubscriptionFixtureTest {

	/** Point 1. */
	public function testTheListSaysTheMembershipIsNotUpToDate(): void {

		$eCustomer = new \selling\Customer(['id' => 1, 'firstName' => 'Alice', 'lastName' => 'zzMots', 'name' => 'Alice zzMots', 'type' => \selling\Customer::PRIVATE, 'email' => NULL]);

		$text = fn(bool $missing, bool $managed) => SubscriptionUi::getAutocompleteCustomer($eCustomer, TRUE, $missing, $managed)['itemHtml'];

		$this->assertTrue(str_contains($text(TRUE, FALSE), 'sans adhésion à jour'), 'une adhésion réglée puis expirée se dit à régler');
		$this->assertFalse(str_contains($text(TRUE, FALSE), 'à régler'), 'la liste demande de régler une adhésion qui n\'existe pas');
		$this->assertTrue(str_contains($text(TRUE, TRUE), 'adhésion à enregistrer'), 'le bureau ne lit plus le geste qui lui revient');
		$this->assertFalse(str_contains($text(FALSE, FALSE), 'adhésion'), 'une adhésion à jour se signale');

	}

	/** Point 2. */
	public function testEachReadsWhoRefillsTheWallet(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract] = $this->scene();

		$this->tune($eContract, ['paymentMode' => Contract::WALLET]);
		$this->customer($eStructureAmap, 'Zzcagnotte', $this->getUser($this->userEmployee), self::EMAIL_EMPLOYEE);

		$this->connect($this->userEmployee);
		$this->forgetSeed();

		$page = $this->renderRoute('amap/'.$eStructureAmap['id'].'/contrats/'.$eContract['id'].'/souscrire');

		$this->assertTrue(str_contains($page, 'ar une cagnotte que vous rechargez'), 'l\'adhérent qui souscrit lit la cagnotte d\'un tiers');
		$this->assertFalse(str_contains($page, 'que l\'adhérent recharge'), 'l\'adhérent se lit à la troisième personne');

		$eContractRead = $this->viewData('amap/'.$eStructureAmap['id'].'/contrats/'.$eContract['id'].'/souscrire')->eContract;
		$rule = html_entity_decode(ContractUi::getRulePayment($eContractRead), ENT_QUOTES);

		$this->assertTrue(str_contains($rule, 'ar une cagnotte que l\'adhérent recharge'), 'le producteur lit qu\'il recharge lui-même la cagnotte');

	}

	/** Point 3. */
	public function testAPastDueIsLateOnTheSubscriptionToo(): void {

		$today = \Clock::date();
		$shift = fn(int $days) => new \DateTimeImmutable($today)->modify($days.' days')->format('Y-m-d');

		$this->assertTrue(str_contains(SubscriptionPaymentUi::getDueState($shift(-1)), 'En retard'), 'une échéance passée ne se dit pas en retard');
		$this->assertTrue(str_contains(SubscriptionPaymentUi::getDueState($shift(-1)), 'util-deck-accent-warning'), 'le retard a perdu sa teinte');
		$this->assertEquals(s("À régler"), SubscriptionPaymentUi::getDueState($today), 'l\'échéance du jour se dit en retard');
		$this->assertEquals(s("À régler"), SubscriptionPaymentUi::getDueState($shift(1)), 'une échéance à venir se dit en retard');

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		$this->tune($eContract, ['paymentMode' => Contract::SCHEDULE, 'paymentCounts' => NULL, 'paymentDates' => [$this->getDeliveryDate($this->nth($cDistribution, 0)), $this->getDeliveryDate($this->nth($cDistribution, 5))]]);

		$eCustomer = $this->customer($eStructureAmap, 'Zzretard', $this->getUser($this->userEmployee), self::EMAIL_EMPLOYEE);
		$eSubscription = $this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution);

		$cSubscriptionPayment = SubscriptionPaymentLib::getBySubscription($eSubscription);

		$this->assertTrue($cSubscriptionPayment->count() > 1, 'témoin : l\'échéancier n\'a pas deux échéances');

		// Le lendemain de la première échéance, qu'aucun règlement n'a couverte.
		$this->setClock(new \DateTimeImmutable($cSubscriptionPayment->first()['dueAt'])->modify('+1 day')->format('Y-m-d').' 10:00:00');

		$this->connect($this->userEmployee);
		$this->forgetSeed();

		$record = $this->dues($this->renderRoute('amap/'.$eStructureAmap['id'].'/souscriptions/'.$eSubscription['id']));

		$this->assertEquals([1, 1, $cSubscriptionPayment->count()], [substr_count($record, 'En retard'), substr_count($record, 'À venir'), preg_match_all('#\d{2}/\d{2}/\d{4}#', $record)], 'la fiche de la souscription ne distingue pas l\'échéance passée de celles qui viennent');

	}

	/** Point 4. */
	public function testAnEmptyReminderSaysItIsOff(): void {

		$eConfiguration = new Configuration(['dutyRemindDays' => NULL, 'dutyAlertDays' => NULL, 'remindDistributionDays' => NULL, 'remindPaymentDays' => NULL]);
		$form = new \util\FormUi();

		foreach(['dutyRemindDays' => 'Désactivé', 'dutyAlertDays' => 'Désactivée', 'remindDistributionDays' => 'Désactivé', 'remindPaymentDays' => 'Désactivé'] as $property => $placeholder) {
			$this->assertTrue(str_contains($form->dynamicField($eConfiguration, $property), 'placeholder="'.$placeholder.'"'), 'le champ vide '.$property.' ne dit pas qu\'aucun e-mail ne part');
		}

	}

	/** Point 5. */
	public function testOneContractRestartsInTheSingular(): void {

		$this->assertEquals([s("Votre contrat repart"), s("Ce contrat repart sur de nouvelles dates, et tout reste modifiable avant de signer.")], SubscriptionUi::getContractsNextTitle(1), 'un seul contrat qui repart se lit au pluriel');
		$this->assertEquals(s("Vos contrats repartent"), SubscriptionUi::getContractsNextTitle(2)[0], 'deux contrats qui repartent se lisent au singulier');

	}

	/** Point 6. */
	public function testNoInvitationWithoutADistributionLeft(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		$endAt = $this->getDeliveryDate($cDistribution->last());

		// Le contrat court encore trois semaines après sa dernière distribution.
		$this->movePeriod($eContract, $eContract['startAt'], new \DateTimeImmutable($endAt)->modify('+21 days')->format('Y-m-d'));

		$eCustomer = $this->customer($eStructureAmap, 'Zzseule', $this->getUser($this->userEmployee), self::EMAIL_EMPLOYEE);
		$eSubscription = $this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution);

		$page = function(string $datetime) use($eStructureAmap, $eSubscription): string {

			$this->setClock($datetime);
			$this->connect($this->userEmployee);
			$this->forgetSeed();

			return $this->renderRoute('amap/'.$eStructureAmap['id'].'/souscriptions/'.$eSubscription['id']);

		};

		$last = $page($endAt.' 08:00:00');
		$after = $page(new \DateTimeImmutable($endAt)->modify('+1 day')->format('Y-m-d').' 08:00:00');

		$this->assertTrue(str_contains($last, 'Inviter un second adhérent'), 'la dernière distribution, encore à venir, ne se partage plus');
		$this->assertTrue(str_contains($after, 'Point de retrait'), 'témoin : la fiche de la souscription ne s\'ouvre plus');
		$this->assertFalse(str_contains($after, 'Inviter un second adhérent'), 'une souscription sans distribution à venir propose de la partager');

	}

	/** Point 7. */
	public function testTheSheetSaysABalanceFromADue(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene();

		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Zzfeuille'), $eProduct, $ePoint, $cDistribution);
		$eProducer = $this->producer($eContract);
		$eDistribution = $this->nth($cDistribution, 0);

		$this->setClock($this->getDeliveryDate($eDistribution).' 18:00:00');
		$this->connect($this->userProducer);

		SaleLib::createByDistribution($eProducer, $eDistribution);

		$eSale = \selling\Sale::model()
			->select(['id', 'priceIncludingVat'])
			->whereShopDate($eDistribution['shopDate'])
			->get();

		$this->updatePreparationStatus($eSale, \selling\Sale::DELIVERED);

		$path = 'ferme/'.$eProducer['producer']['id'].'/amap/'.$eProducer['id'].'/distributions/'.$eDistribution['id'].'/feuille';
		$sheet = function(int $user, string $path): string {

			$this->connect($user);
			$this->forgetSeed();

			return $this->flatten($this->renderRoute($path));

		};
		$print = function() use($eStructureAmap, $eDistribution): string {

			$this->forgetSeed();

			$data = $this->pdfData($eStructureAmap, $eDistribution);

			return $this->flatten(new SheetUi()->getPdf($data->eDistribution, $data->cProducer, $data->eProducer, $data->eProducerSelected));

		};

		$amount = $this->flatten(\util\TextUi::money($eSale['priceIncludingVat']));

		$this->assertTrue(str_contains($sheet($this->userProducer, $path), $amount.' ce jour Encaisser '.$amount), 'le geste qui dit la vente à régler a disparu, ou la feuille le répète');
		$this->assertTrue(str_contains($print(), $amount.' À régler'), 'le document imprimé donne un montant sans dire qu\'il reste à régler');

		$this->connect($this->userProducer);

		\payment\PaymentTransactionLib::addCollection(\selling\SaleLib::getById($eSale['id']), new \Collection([new \payment\Payment([
			'method' => \payment\MethodLib::getById($this->methodCash()),
			'amountIncludingVat' => $eSale['priceIncludingVat'],
			'status' => \payment\Payment::PAID,
			'paidAt' => \Clock::date()
		])]));

		$this->assertFalse(str_contains($print(), 'À régler'), 'une vente réglée se dit encore à régler');

		$this->connect(self::USER);
		$this->tune($eContract, ['paymentMode' => Contract::WALLET]);
		$this->connect($this->userProducer);

		$eDistributionNext = $this->nth($cDistribution, 1);

		$this->setClock($this->getDeliveryDate($eDistributionNext).' 08:00:00');

		$this->executePage('amap/wallet:doCredit', [
			'id' => $eProducer['id'],
			'customer' => SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection())['customerProducer']['id'],
			'amount' => '42.5',
			'method' => $this->methodCash(),
			'paidAt' => \Clock::date()
		]);

		$this->assertTrue(
			str_contains($sheet($this->userProducer, str_replace('/'.$eDistribution['id'].'/feuille', '/'.$eDistributionNext['id'].'/feuille', $path)), 'Solde '.$this->flatten(\util\TextUi::money(42.5))),
			'le solde d\'une cagnotte se lit comme un montant à encaisser'
		);

	}

	/** Points 8 et 9. */
	public function testAnEmptyWalletSaysOnlyWhatIsMissing(): void {

		$balance = fn(float $free, float $reserved) => $this->flatten(new \ReflectionMethod(WalletUi::class, 'getGauge')->invoke(
			NULL,
			new \selling\Customer(['id' => 1, 'balanceFree' => $free, 'balanceReserved' => $reserved, 'uncoveredAt' => NULL]),
			'late',
			['done' => 0.0, 'missing' => 9.2]
		));

		$this->assertFalse(str_contains($balance(-9.2, 0.0), 'Solde'), 'un solde négatif se dit à côté de ce qui manque');
		$this->assertFalse(str_contains($balance(0.0, 0.0), 'Solde'), 'une cagnotte vide dit son solde à côté de ce qui manque');
		$this->assertTrue(str_contains($balance(4.0, 0.0), 'Solde 4,00 €'), 'le solde qui reste ne se dit plus');
		$this->assertTrue(str_contains($balance(0.0, 5.0), 'Solde 0,00 €'), 'la part réservée se lit sans le solde libre');
		$this->assertTrue(str_contains($balance(0.0, 5.0), '5,00 € réservés'), 'la part réservée ne se dit plus');

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(privatePrice: 10.0);

		$this->tune($eContract, ['paymentMode' => Contract::WALLET]);
		$this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Agathe'), $eProduct, $ePoint, $cDistribution);

		$this->connect($this->userProducer);

		$eProducer = $this->producer($eContract);
		$screen = $this->flatten($this->renderRoute('ferme/'.$this->structureFirst.'/amap/'.$eProducer['id'].'/reglements?mode=wallet'));

		$this->assertTrue(str_contains($screen, 'Agathe'), 'témoin : la cagnotte n\'est pas dans le tableau');
		$this->assertTrue(str_contains($screen, 'À recharger'), 'les cagnottes à recharger ne le disent pas');
		$this->assertFalse(str_contains($screen, 'À créditer'), 'les cagnottes à recharger se disent à créditer');

		// La feuille du jour, où la ligne dit déjà ce qui est à recharger.
		$eDistribution = $this->nth($cDistribution, 0);
		$this->setClock($this->getDeliveryDate($eDistribution).' 08:00:00');

		$sheet = $this->flatten($this->renderRoute('ferme/'.$this->structureFirst.'/amap/'.$eProducer['id'].'/distributions/'.$eDistribution['id'].'/feuille'));

		$this->assertTrue(str_contains($sheet, 'à recharger'), 'témoin : la feuille ne demande rien à la cagnotte vide');
		$this->assertFalse(str_contains($sheet, 'Solde 0,00'), 'la feuille dit le solde nul à côté de ce qui est à recharger');

	}

	/** Les échéances de la fiche, sans le reste de la page. */
	private function dues(string $html): string {

		$dues = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('.amap-payment-dues');

		return ($dues === NULL) ? '' : $dues->textContent;

	}

}
