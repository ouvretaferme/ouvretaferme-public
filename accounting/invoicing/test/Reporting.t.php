<?php
namespace invoicing;

/**
 * La date limite pour déclarer un encaissement, selon le régime de TVA de la structure au jour de l'encaissement (CGI,
 * ann. IV, art. 41 septies P).
 *
 * Les jours sont pris en 2028 et 2029, une année bissextile et une qui ne l'est pas, après l'entrée en vigueur de la
 * déclaration. Les dates attendues sont écrites à la main depuis le texte. Le décor pose la réponse sur la TVA dans son historique et
 * le régime sur l'exercice du jour, comme les écrans les écrivent.
 *
 * Lancement : dev/test package=invoicing file=Reporting
 */
class ReportingTest extends \account\AccountingTest {

	public function testDeadlineByVatSystem(): void {

		foreach([
			\financialYear\FinancialYear::REEL_NORMAL => ['2029-01-12' => '2029-02-10', '2029-01-31' => '2029-02-10', '2029-03-01' => '2029-04-10', '2029-12-31' => '2030-01-10'],
			\financialYear\FinancialYear::REEL_SIMPLIFIE => ['2029-01-12' => '2029-02-28', '2029-03-31' => '2029-04-30', '2029-12-05' => '2030-01-30'],
			\financialYear\FinancialYear::SIMPLIFIE_AGRICOLE => ['2029-01-12' => '2029-02-28', '2029-02-28' => '2029-03-30', '2029-07-15' => '2029-08-30'],
		] as $vatSystem => $deadlines) {

			$this->setVat(TRUE, $vatSystem);

			foreach($deadlines as $date => $deadline) {
				$this->assertEquals($deadline, $this->getDeadline($this->eStructure, $date), $vatSystem.', encaissé le '.$date);
			}

		}

	}

	/** Février d'une année bissextile a 29 jours. */
	public function testDeadlineInALeapYear(): void {

		$this->setVat(TRUE, \financialYear\FinancialYear::SIMPLIFIE_AGRICOLE, 2028);

		$this->assertEquals('2028-02-29', $this->getDeadline($this->eStructure, '2028-01-12'));

	}

	/** Franchise en base ou remboursement forfaitaire : janvier et février ensemble, puis mars et avril. */
	public function testDeadlineWithoutVat(): void {

		$this->setVat(FALSE, NULL);

		foreach([
			'2029-01-12' => '2029-03-30',
			'2029-02-28' => '2029-03-30',
			'2029-03-01' => '2029-05-30',
			'2029-11-02' => '2030-01-30',
			'2029-12-31' => '2030-01-30',
		] as $date => $deadline) {
			$this->assertEquals($deadline, $this->getDeadline($this->eStructure, $date), 'sans TVA, encaissé le '.$date);
		}

	}

	/** Un régime inconnu rend la date la plus proche des trois, jamais une date trop tardive. */
	public function testDeadlineWithAnUnknownVatSystem(): void {

		$this->setVat(NULL, \financialYear\FinancialYear::SIMPLIFIE_AGRICOLE);
		$this->assertEquals('2029-02-10', $this->getDeadline($this->eStructure, '2029-01-12'), 'la structure n\'a pas dit si elle est redevable de la TVA');

		$this->setVat(TRUE, NULL);
		$this->assertEquals('2029-02-10', $this->getDeadline($this->eStructure, '2029-01-12'), 'l\'exercice n\'a pas de régime de TVA');

		$this->setVat(TRUE, \financialYear\FinancialYear::SIMPLIFIE_AGRICOLE);
		\financialYear\FinancialYear::model()->whereStartDate('>=', '2029-01-01')->delete();
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);
		$this->assertEquals('2029-02-10', $this->getDeadline($this->eStructure, '2029-01-12'), 'aucun exercice ne porte ce jour');

	}

	/** Le régime est celui du jour de l'encaissement, et non celui d'aujourd'hui. */
	public function testDeadlineReadsTheVatSystemOfTheDay(): void {

		$this->setVat(FALSE, \financialYear\FinancialYear::REEL_NORMAL);
		$this->addVatHistory(TRUE, '2029-04-01');

		$this->assertEquals('2029-05-30', $this->getDeadline($this->eStructure, '2029-03-15'), 'avant le passage à la TVA');
		$this->assertEquals('2029-05-10', $this->getDeadline($this->eStructure, '2029-04-15'), 'après');

	}

	/** Le régime change d'un exercice à l'autre : chaque encaissement suit celui de son exercice. */
	public function testDeadlineReadsTheFinancialYearOfTheDay(): void {

		$this->setVat(TRUE, \financialYear\FinancialYear::REEL_NORMAL);
		$this->addFinancialYear(\financialYear\FinancialYear::REEL_SIMPLIFIE, 2030);

		$this->assertEquals([
			'2029-12-31' => '2030-01-10',
			'2030-01-01' => '2030-02-28',
		], ReportingLib::getDeadlines($this->eStructure, ['2029-12-31', '2030-01-01']), 'réel normal en 2029, simplifié en 2030');

	}

	/** Le texte est français : aucune date ne se donne à une structure d'un autre pays. */
	public function testNoDeadlineOutsideFrance(): void {

		$this->setVat(TRUE, \financialYear\FinancialYear::REEL_NORMAL);

		$eStructure = clone $this->eStructure;
		$eStructure['legalCountry'] = new \user\Country(['id' => \user\UserSetting::COUNTRY_BELGIUM[0]]);

		$this->assertEquals('2029-02-10', $this->getDeadline($this->eStructure, '2029-01-12'), 'témoin : la même structure en France');
		$this->assertEquals(NULL, $this->getDeadline($eStructure, '2029-01-12'), 'en Belgique');

	}

	/** Une connexion expirée depuis des semaines : les jours en attente se lisent ensemble, chacun avec son régime. */
	public function testDeadlinesOfSeveralDaysAreReadTogether(): void {

		$this->setVat(FALSE, \financialYear\FinancialYear::REEL_NORMAL);
		$this->addVatHistory(TRUE, '2029-04-01');

		$dates = array_map(fn(int $day) => date('Y-m-d', strtotime('2029-03-20 + '.$day.' days')), range(0, 29));

		$countQueries = function(array $dates): int {

			\financialYear\FinancialYearLib::deleteCache($this->eStructure);

			return $this->countQueries(fn() => ReportingLib::getDeadlines($this->eStructure, $dates));

		};

		$this->assertEquals(array_fill_keys(array_slice($dates, 0, 12), '2029-05-30') + array_fill_keys(array_slice($dates, 12), '2029-05-10'), ReportingLib::getDeadlines($this->eStructure, $dates), 'mars en franchise, avril au réel normal');
		$this->assertEquals($countQueries([$dates[29]]), $countQueries($dates), 'autant de requêtes pour trente jours que pour un');

	}

	private function getDeadline(\structure\Structure $eStructure, string $date): ?string {
		return ReportingLib::getDeadlines($eStructure, [$date])[$date] ?? NULL;
	}

	/** Sans Lib ni build() : le décor pose l'historique et l'exercice que les écrans écrivent par étapes. */
	private function setVat(?bool $hasVat, ?string $vatSystem, int $year = 2029): void {

		\structure\ConfigurationHistory::model()->whereStructure($this->eStructure)->delete();

		if($hasVat === NULL) {
			$this->addVatHistory(TRUE, '2099-01-01');
		} else {
			$this->addVatHistory($hasVat, '2020-01-01');
		}

		\financialYear\FinancialYear::model()
			->whereStartDate('>=', '2027-01-01')
			->delete();

		$this->addFinancialYear($vatSystem, $year);

	}

	private function addFinancialYear(?string $vatSystem, int $year): void {

		$eFinancialYearSource = \financialYear\FinancialYear::model()
			->select(\financialYear\FinancialYear::model()->getProperties())
			->sort(['id' => SORT_ASC])
			->get();

		if($eFinancialYearSource->empty()) {
			throw new \Exception('La structure de référence #'.static::STRUCTURE.' n\'a aucun exercice');
		}

		$eFinancialYear = clone $eFinancialYearSource;
		$eFinancialYear->offsetUnset('id');
		$eFinancialYear->merge(['startDate' => $year.'-01-01', 'endDate' => $year.'-12-31', 'vatSystem' => $vatSystem]);

		\financialYear\FinancialYear::model()->insert($eFinancialYear);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}

	private function addVatHistory(bool $hasVat, string $effectiveAt): void {

		$eConfigurationHistory = new \structure\ConfigurationHistory([
			'structure' => $this->eStructure,
			'field' => 'hasVat',
			'value' => ['hasVat' => $hasVat],
			'effectiveAt' => $effectiveAt,
		]);

		\structure\ConfigurationHistory::model()->insert($eConfigurationHistory);

	}

}
?>
