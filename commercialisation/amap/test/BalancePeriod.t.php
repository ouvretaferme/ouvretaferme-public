<?php
namespace amap;

/**
 * La part d'un contrat qui déborde de la période du bilan est la somme des montants de ses
 * distributions de la période, que lisent l'export du bilan et le bilan de l'année. Un partage au
 * nombre de dates se trompe dès que deux dates n'ont pas le même montant :
 * 1. l'adhérent arrivé en cours de contrat ne compte rien avant sa première distribution ;
 * 2. une commande par date compte ce qui est commandé à chacune ;
 * 3. un panier reporté compte dans la période qui le sert, une absence facturée sans report dans la
 *    sienne ;
 * 4. deux périodes qui se suivent s'additionnent en l'engagé du contrat, au centime ;
 * 5. les exports écrivent leurs montants et leurs quantités avec une virgule ;
 * 6. le titre du bilan dit la période, et la charte ne s'y compte que sur une année.
 *
 * Lancement : dev/test package=amap file=BalancePeriod
 */
class BalancePeriodTest extends BalanceFixtureTest {

	/** Quatre dates à 12,50 €. Ada les prend toutes, Zoé les deux dernières. */
	public function testAMemberArrivedLateCountsFromItsFirstDistribution(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(4, 12.5);

		$this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Ada'), $eProduct, $ePoint, $cDistribution);
		$this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Zoé'), $eProduct, $ePoint, $cDistribution, [$this->nth($cDistribution, 2)['id'], $this->nth($cDistribution, 3)['id']]);

		$this->assertShares($eStructureAmap, $eContract, $cDistribution, 75.0, [25.0, 50.0], 'l\'arrivée de Zoé à la troisième date');

	}

	/** Une commande par date à 2,00 € la pièce : une à la première date, cinq à la troisième. */
	public function testAnOrderCountsAtItsDate(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(4, 2.0);
		[, $eCustomer] = $this->orderByDate($eStructureAmap, $eContract);

		$this->engageGrid($eStructureAmap, $eContract, $eCustomer, $ePoint, [
			$this->nth($cDistribution, 0)['id'].'_'.$eProduct['id'] => 1,
			$this->nth($cDistribution, 2)['id'].'_'.$eProduct['id'] => 5
		]);

		$this->assertShares($eStructureAmap, $eContract, $cDistribution, 12.0, [2.0, 10.0], 'une commande par date');

	}

	/** Ada s'absente de la première date et prend son panier à la quatrième, puis perd sa date d'accueil. */
	public function testAPostponedBasketCountsInThePeriodThatServesIt(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(4, 12.5);

		$this->tune($eContract, ['absence' => Contract::POSTPONE]);

		$eSubscription = $this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Ada'), $eProduct, $ePoint, $cDistribution);

		$eSubscriptionDistribution = $this->lineAt($eSubscription, $this->nth($cDistribution, 0));

		SubscriptionDistributionLib::absent($eSubscriptionDistribution, ['postponedTo' => $this->nth($cDistribution, 3)['id']]);

		$this->assertShares($eStructureAmap, $eContract, $cDistribution, 50.0, [12.5, 37.5], 'une absence reportée à la quatrième date');

		// Sans build() : le décor veut l'absence encore sans date d'accueil, que le formulaire refuse tant
		// qu'une date peut la recevoir (`postponedTo.missing`).
		SubscriptionDistribution::model()->update($eSubscriptionDistribution, ['postponedTo' => new Distribution()]);

		$this->assertShares($eStructureAmap, $eContract, $cDistribution, 50.0, [25.0, 25.0], 'une absence facturée sans report');

	}

	/** Trois paniers à 3,335 € facturés 10,01 € : 6,67 € pour les deux premiers, 3,34 € pour le dernier. */
	public function testTwoPeriodsAddUpToTheCent(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(4, 3.335);

		$this->tune($eContract, ['paymentMode' => Contract::INVOICE, 'invoicing' => Contract::MONTHLY]);

		$this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Ada'), $eProduct, $ePoint, $cDistribution, array_slice($cDistribution->getIds(), 0, 3));

		$this->assertShares($eStructureAmap, $eContract, $cDistribution, 10.01, [6.67, 3.34], 'un prix au millième facturé');

	}

	public function testTheExportsWriteTheirDecimalsWithAComma(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(4, 1.5);

		$this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Ada'), $eProduct, $ePoint, $cDistribution, [$this->nth($cDistribution, 0)['id']]);

		$first = $this->getDeliveryDate($this->nth($cDistribution, 0));

		$this->setClock($first.' 10:00:00');

		$uiCsv = new CsvUi();

		$deliveries = $uiCsv->getExportDeliveries(CsvLib::getExportDeliveries($eStructureAmap, substr($first, 0, 7)));
		$line = array_find($deliveries, fn(array $line) => $line[3] === $eContract['name']);

		$this->assertEquals('1', $line[6], 'une quantité entière ne s\'écrit pas sans décimale');

		$eSubscription = Subscription::model()->select(['id', 'number'])->whereContract($eContract)->get();

		// Sans build() : le décor veut une part de formule, que la grille de souscription calcule.
		Subscription::model()->update($eSubscription, ['number' => 0.33]);

		$deliveries = $uiCsv->getExportDeliveries(CsvLib::getExportDeliveries($eStructureAmap, substr($first, 0, 7)));
		$line = array_find($deliveries, fn(array $line) => $line[3] === $eContract['name']);

		$this->assertEquals('0,33', $line[6], 'la quantité livrée s\'écrit avec un point');

		$balance = $uiCsv->getExportBalance(CsvLib::getExportBalance($eStructureAmap, FALSE), FALSE);
		$line = array_find($balance, fn(array $line) => $line[1] === 'Ada');

		$this->assertEquals('0,5', $line[4], 'le montant des contrats s\'écrit avec un point');

	}

	/** « Bilan de l'année » sur une année pleine, « Bilan de la période » sur un mois comme sur deux ans. */
	public function testTheTitleSaysThePeriod(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		$eStructureAmap = $this->getStructure($this->amap);

		$titles = [
			['2027-01-01', '2027-12-31', s("Bilan de l'année")],
			['2026-09-01', '2027-08-31', s("Bilan de l'année")],
			['2027-04-01', '2027-04-30', s("Bilan de la période")],
			['2026-01-01', '2027-12-31', s("Bilan de la période")]
		];

		foreach($titles as [$startAt, $endAt, $title]) {

			$this->assertEquals($title, ReviewUi::getTitle(ReviewLib::get($eStructureAmap, $startAt, $endAt)), 'du '.$startAt.' au '.$endAt);

		}

	}

	/** Deux moitiés du contrat, et la somme des deux. */
	private function assertShares(\structure\Structure $eStructureAmap, Contract $eContract, \Collection $cDistribution, float $engaged, array $shares, string $label): void {

		$dates = [];

		foreach([0, 1, 2, 3] as $position) {
			$dates[] = $this->getDeliveryDate($this->nth($cDistribution, $position));
		}

		foreach([[$dates[0], $dates[1]], [$dates[2], $dates[3]]] as $half => [$startAt, $endAt]) {

			$cContract = BalanceLib::getByPeriod($eStructureAmap, $startAt, $endAt);

			$this->assertEquals($engaged, $cContract[$eContract['id']]['engaged'], $label.' : l\'engagé du contrat entier');
			$this->assertEquals($shares[$half], $cContract[$eContract['id']]['engagedInPeriod'], $label.' : la part de la moitié '.($half + 1));

		}

		$cContract = BalanceLib::getByPeriod($eStructureAmap, $dates[0], $dates[3]);

		$this->assertEquals($engaged, $cContract[$eContract['id']]['engagedInPeriod'], $label.' : la période du contrat entier');

	}

	private function lineAt(Subscription $eSubscription, Distribution $eDistribution): SubscriptionDistribution {

		return SubscriptionDistribution::model()
			->select(SubscriptionDistribution::getSelection())
			->whereSubscription($eSubscription)
			->whereDistribution($eDistribution)
			->get();

	}

}
