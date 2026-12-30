<?php
namespace amap;

/**
 * Une échéance ajoutée ou déplacée à une date passée est refusée sur son champ. Celle que le contrat porte déjà
 * et qui est passée depuis reste, et n'empêche pas d'enregistrer le reste.
 */
class ContractPaymentPastTest extends SubscriptionFixtureTest {

	const REFUSED = [\FailAction::class, 'Contract::paymentDates.past'];

	public function testAPastDateIsRefusedAndTodayIsNot(): void {

		[$eContract, $dates] = $this->scheduleScene();

		$this->assertEquals(self::REFUSED, $this->savePayment($eContract, [$this->day(-1), $dates[2]]), 'une échéance d\'hier est acceptée');
		$this->assertEquals([$dates[0], $dates[2]], $this->paymentDates($eContract), 'le refus a changé les échéances');

		$this->savePayment($eContract, [\Clock::date(), $dates[2]]);
		$this->assertEquals([\Clock::date(), $dates[2]], $this->paymentDates($eContract), 'l\'échéance du jour n\'est pas enregistrée');

	}

	public function testAKeptDateGonePastDoesNotBlockTheOthers(): void {

		[$eContract, $dates] = $this->scheduleScene();

		$this->setClock(new \DateTimeImmutable($dates[0])->modify('+1 day')->format('Y-m-d').' 10:00:00');

		$this->savePayment($eContract, [$dates[0], $dates[3]]);
		$this->assertEquals([$dates[0], $dates[3]], $this->paymentDates($eContract), 'l\'échéance passée du contrat bloque le changement d\'une autre');

		$moved = new \DateTimeImmutable($dates[0])->modify('-1 day')->format('Y-m-d');

		$this->assertEquals(self::REFUSED, $this->savePayment($eContract, [$moved, $dates[3]]), 'une échéance se déplace à une autre date passée');
		$this->assertEquals([$dates[0], $dates[3]], $this->paymentDates($eContract), 'le refus a déplacé l\'échéance');

	}

	/** « Une échéance par mois » ne propose que des dates que l'enregistrement accepte. */
	public function testTheMonthlyDatesAreToCome(): void {

		[$eContract, $dates] = $this->scheduleScene();

		$this->setClock(new \DateTimeImmutable($dates[0])->modify('+1 day')->format('Y-m-d').' 10:00:00');

		$monthly = ContractLib::getPaymentDatesMonthly($eContract, ContractLib::getDistributionsByContract($eContract));

		$this->assertEquals($dates[1], $monthly[0], 'la première échéance proposée n\'est pas la première distribution à venir');

	}

	private function scheduleScene(): array {

		$this->connect(self::USER);

		[, $eContract, , , $cDistribution] = $this->scene();

		$dates = array_values($cDistribution->makeArray(fn(Distribution $eDistribution) => $this->getDeliveryDate($eDistribution)));

		$this->tune($eContract, ['paymentMode' => Contract::SCHEDULE, 'paymentDates' => [$dates[0], $dates[2]]]);

		$this->connect($this->userProducer);

		return [ContractLib::getById($eContract['id'], Contract::getSelection()), $dates];

	}

	private function savePayment(Contract $eContract, array $paymentDates): array {

		return $this->executePage('amap/contract:doUpdatePayment', [
			'id' => $eContract['id'],
			'paymentMode' => Contract::SCHEDULE,
			'paymentMethods' => [$this->methodCash()],
			'paymentMethodDefault' => $this->methodCash(),
			'invoicing' => Contract::MONTHLY,
			'paymentIban' => '',
			'paymentTransferLabel' => '',
			'paymentCheckOrder' => '',
			'paymentMin' => '',
			'paymentDates' => $paymentDates,
			'paymentCounts' => []
		]);

	}

	private function paymentDates(Contract $eContract): ?array {
		return Contract::model()->select(['paymentDates'])->whereId($eContract)->get()['paymentDates'];
	}

}
?>
