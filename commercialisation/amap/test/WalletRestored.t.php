<?php
namespace amap;

/**
 * Une distribution annulée puis rétablie sous un échéancier entièrement réglé : ce que l'adhérent a versé et qui est
 * encore dans sa cagnotte couvre le panier rétabli, et ce qui lui a été rendu entre-temps se redemande, une fois.
 */
class WalletRestoredTest extends WalletOverpaidFixtureTest {

	private \payment\Method $eMethodCheck;

	/** Le dernier chèque, déposé pour plus que son échéance, règle le panier rétabli : rien n'est redemandé. */
	public function testACheckAlreadyDepositedCoversTheRestoredBasket(): void {

		[$eContract, $eSubscription, $eDistribution] = $this->paidScene('Alice', check: TRUE);

		$this->assertEquals([80.0, 70.0, 10.0], $this->shares($eSubscription), 'témoin : le chèque déposé ne laisse pas 10 € au solde libre');
		$this->assertEquals([10.0, [['toReturn', 10.0]]], $this->toReturn($eContract, $eSubscription), 'témoin : les 10 € ne sont pas à rendre');

		$this->restore($eDistribution);

		$this->assertEquals([[40.0, TRUE], [40.0, TRUE]], $this->payments($eSubscription), 'une échéance redemande l\'argent du chèque déposé');
		$this->assertEquals([80.0, 80.0, 0.0], $this->shares($eSubscription), 'l\'argent du chèque n\'est pas réservé au panier rétabli');
		$this->assertEquals([0.0, []], $this->toReturn($eContract, $eSubscription), 'l\'argent du panier rétabli est encore à rendre');

	}

	/** Le producteur a rendu 10 € : le panier rétabli les redemande, et leur règlement remet la cagnotte au montant du contrat. */
	public function testWhatWasReturnedIsAskedAgainOnce(): void {

		[$eContract, $eSubscription, $eDistribution] = $this->paidScene('Bruno');

		$this->refund($eContract, $eSubscription, '10.00');
		$this->restore($eDistribution);

		$this->assertEquals([[10.0, FALSE], [40.0, TRUE], [40.0, TRUE]], $this->payments($eSubscription), 'les 10 € rendus ne sont pas redemandés');
		$this->assertEquals([70.0, 70.0, 0.0], $this->shares($eSubscription), 'la somme rendue manque aussi à la cagnotte');
		$this->assertEquals([0.0, []], $this->toReturn($eContract, $eSubscription), 'la somme est demandée deux fois');

		SubscriptionPaymentLib::recalculateBySubscriptions(new \Collection([$eSubscription['id'] => $eSubscription]));

		$this->assertEquals([[10.0, FALSE], [40.0, TRUE], [40.0, TRUE]], $this->payments($eSubscription), 'un second recalcul change l\'échéance');

		$this->payFirst($eSubscription);

		$this->assertEquals([80.0, 80.0, 0.0], $this->shares($eSubscription), 'l\'échéance réglée ne remet pas la cagnotte au montant du contrat');

		$this->cancelDistribution($eDistribution);

		$this->assertEquals([80.0, 70.0, 10.0], $this->shares($eSubscription), 'la distribution annulée de nouveau ne libère pas son panier');
		$this->assertEquals([10.0, [['toReturn', 10.0]]], $this->toReturn($eContract, $eSubscription), 'le second trop-versé n\'est pas à rendre');

	}

	/** Le chèque déposé pour plus que son échéance, puis le trop-versé rendu : seul l'argent rendu se redemande. */
	public function testAReturnedCheckGapIsAskedAgain(): void {

		[$eContract, $eSubscription, $eDistribution] = $this->paidScene('Aude', check: TRUE);

		$this->refund($eContract, $eSubscription, '4.00');
		$this->restore($eDistribution);

		$this->assertEquals([[4.0, FALSE], [40.0, TRUE], [40.0, TRUE]], $this->payments($eSubscription), 'l\'échéance ne vaut pas la seule somme rendue');
		$this->assertEquals([76.0, 76.0, 0.0], $this->shares($eSubscription), 'ce qui reste du chèque n\'est pas réservé au contrat');

	}

	/** Un crédit que l'adhérent verse hors de ses échéances reste à lui : il ne solde pas ce qui a été rendu. */
	public function testACreditOfAnotherOriginDoesNotSettleTheBasket(): void {

		[$eContract, $eSubscription, $eDistribution] = $this->paidScene('Clara');

		$this->refund($eContract, $eSubscription, '10.00');
		$this->credit($eSubscription, 25.0);
		$this->restore($eDistribution);

		$this->assertEquals([[10.0, FALSE], [40.0, TRUE], [40.0, TRUE]], $this->payments($eSubscription), 'un crédit d\'une autre origine a réglé le contrat');
		$this->assertEquals([95.0, 70.0, 25.0], $this->shares($eSubscription), 'le crédit libre est réservé au contrat');

	}

	/** Un remboursement est noté sur la fiche : il ne se redemande pas sur un autre contrat de l'adhérent. */
	public function testAnotherContractOfTheMemberIsNotAsked(): void {

		[$eContract, $eSubscription, $eDistribution, $eStructureAmap, $eProduct, $ePoint, $cDistribution] = $this->paidScene('Denis');

		$eContractOther = $this->contract($this->producer($eContract), $this->getDeliveryDate($this->nth($cDistribution, 0)), $this->getDeliveryDate($this->nth($cDistribution, 7)));
		$this->line($eContractOther, $eProduct, $this->ownCatalog($this->shop($eStructureAmap)));
		$this->tune($eContractOther, ['status' => Contract::OPEN, 'paymentMode' => Contract::SCHEDULE, 'paymentDates' => [$this->getDeliveryDate($this->nth($cDistribution, 0))]]);

		$eSubscriptionOther = $this->engage($eStructureAmap, $eContractOther, $this->customerMember($eSubscription), $eProduct, $ePoint, new \Collection([$this->nth($cDistribution, 0), $this->nth($cDistribution, 1)]));
		$this->payFirst($eSubscriptionOther);

		$this->assertEquals([[20.0, TRUE]], $this->payments($eSubscriptionOther), 'témoin : le second contrat n\'est pas réglé');

		$this->refund($eContract, $eSubscription, '10.00');
		$this->recalculate($eSubscriptionOther);

		$this->assertEquals([[20.0, TRUE]], $this->payments($eSubscriptionOther), 'le second contrat redemande une somme rendue sur le premier');

		$this->restore($eDistribution);
		$this->recalculate($eSubscriptionOther);

		$this->assertEquals([[10.0, FALSE], [40.0, TRUE], [40.0, TRUE]], $this->payments($eSubscription), 'le contrat rétabli ne redemande pas la somme rendue');
		$this->assertEquals([[20.0, TRUE]], $this->payments($eSubscriptionOther), 'la somme rendue est demandée sur les deux contrats');

	}

	/**
	 * 80 € réglés, puis la sixième distribution annulée. Au chèque, les deux sont remis avant l'annulation et le second
	 * n'est déposé qu'après elle.
	 */
	private function paidScene(string $firstName, bool $check = FALSE): array {

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->overpaidScene();

		$eStructure = $this->getStructure($this->structureFirst);
		$this->eMethodCheck = $this->inStructure($eStructure, fn() => \payment\MethodLib::getByFqn($eStructure, \payment\MethodLib::CHECK));

		$this->tune($eContract, [
			'paymentMethods' => [$this->methodCash(), $this->eMethodCheck['id']],
			'paymentMethodDefault' => $check ? $this->eMethodCheck : new \payment\Method(['id' => $this->methodCash()]),
			'absence' => Contract::DEDUCT
		]);

		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, $firstName, $this->getUser($this->userEmployee)), $eProduct, $ePoint, $cDistribution);
		$eDistribution = $this->nth($cDistribution, 5);

		if($check) {

			$payments = SubscriptionPaymentLib::getBySubscription($eSubscription)->getIds();

			foreach($payments as $id) {
				$this->postAsProducer('amap/subscriptionPayment:doReceiveCheck', ['id' => $id]);
			}

			$this->postAsProducer('amap/subscriptionPayment:doPay', ['id' => $payments[0], 'method' => $this->eMethodCheck['id']]);
			$this->cancelDistribution($eDistribution);
			$this->postAsProducer('amap/subscriptionPayment:doPay', ['id' => $payments[1], 'method' => $this->eMethodCheck['id']]);

		} else {

			$this->payFirst($eSubscription);
			$this->payFirst($eSubscription);
			$this->cancelDistribution($eDistribution);

		}

		return [$eContract, $eSubscription, $eDistribution, $eStructureAmap, $eProduct, $ePoint, $cDistribution];

	}

	private function cancelDistribution(Distribution $eDistribution): void {

		$this->executePage('amap/distribution:doCancelCollection', ['ids' => [$eDistribution['id']]]);

		$this->assertEquals(Distribution::CANCELED, DistributionLib::getById($eDistribution['id'])['status'], 'témoin : la distribution n\'est pas annulée');

	}

	private function restore(Distribution $eDistribution): void {

		$this->executePage('amap/distribution:doRestoreCollection', ['ids' => [$eDistribution['id']]]);

		$this->assertEquals(Distribution::ACTIVE, DistributionLib::getById($eDistribution['id'])['status'], 'témoin : la distribution n\'est pas rétablie');

	}

	private function refund(Contract $eContract, Subscription $eSubscription, string $amount): void {

		$this->postAsProducer('amap/wallet:doRefund', [
			'id' => $this->producer($eContract)['id'],
			'customer' => $this->customerProducer($eSubscription)['id'],
			'amount' => $amount,
			'method' => $this->methodCash(),
			'paidAt' => \Clock::date()
		]);

	}

	private function postAsProducer(string $path, array $input): void {

		$this->connect($this->userProducer);
		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage($path, $input), 'témoin : '.$path.' est refusé');
		$this->connect(self::USER);

	}

	private function recalculate(Subscription $eSubscription): void {
		SubscriptionPaymentLib::recalculateBySubscriptions(new \Collection([$eSubscription['id'] => $eSubscription]));
	}

	private function customerMember(Subscription $eSubscription): \selling\Customer {

		$customer = Subscription::model()->select(['customer'])->whereId($eSubscription)->get()['customer']['id'];

		return $this->inStructure($this->getStructure($this->amap), fn() => \selling\CustomerLib::getById($customer));

	}

	/** Chaque échéance dans l'ordre des dates : son montant, et si elle est réglée. */
	private function payments(Subscription $eSubscription): array {
		return array_values(SubscriptionPaymentLib::getBySubscription($eSubscription)->makeArray(fn(SubscriptionPayment $eSubscriptionPayment) => [$eSubscriptionPayment['amount'], $eSubscriptionPayment['paidAt'] !== NULL]));
	}

}
?>
