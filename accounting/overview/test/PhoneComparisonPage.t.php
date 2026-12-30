<?php
namespace overview;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';
require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';

/**
 * Ce que l'adresse demande au téléphone arrive au tableau : le brut du bilan, et l'exercice que le dossier de gestion compare
 * au premier. La route est jouée puis sa vue rendue, sans le gabarit : c'est le passage de l'une à l'autre qui est éprouvé.
 * Les montants d'un rang et les autres écrans se jugent dans `PhoneComparisonTest`.
 *
 * Sur F5, dont les exercices 2026 et 2027 sont clos le temps du cas, le dossier n'étant ouvert qu'à un exercice clos.
 *
 * Lancement : dev/test package=overview file=PhoneComparisonPage
 */
class PhoneComparisonPageTest extends \account\AccountingTest {

	use \structure\PageReplayFixture;
	use \main\PhoneFixture;

	const STRUCTURE = \structure\FixtureLib::F5;

	public function testTheGrossOfTheBalanceSheet(): void {

		foreach([[[], FALSE], [['gross' => '1'], TRUE], [['gross' => '1', 'netOnly' => '1'], FALSE]] as [$input, $hasGross]) {

			$document = $this->getPhoneDocument($this->renderPage('bilan', AnalyzeLib::TAB_BALANCE_SHEET, '2026', $input));
			$case = http_build_query($input).' : ';

			$this->assertEquals(2, count($this->getPhoneCompareHeads($document)), $case.'contrôle du décor : l\'actif et le passif se comparent à 2025');
			$this->assertEquals($hasGross, str_contains(implode(' ', array_map($this->getPhoneText(...), iterator_to_array($document->querySelectorAll('.util-table-compare > tbody')))), 'Brut'), $case.'le brut ne se lit que demandé');

		}

	}

	/** Une valeur qui n'est pas le rang d'un exercice du dossier rend le premier des exercices à comparer. */
	public function testTheExerciseOfTheManagementFile(): void {

		// Sans la clôture du produit, qui demanderait un bilan juste et des états édités : seul l'état ouvre le dossier
		foreach(['2026' => '2027-01-15', '2027' => '2028-01-15'] as $year => $closeDate) {
			\financialYear\FinancialYear::model()->update($this->financialYearByYear((string)$year), ['status' => \financialYear\FinancialYear::CLOSE, 'closeDate' => $closeDate]);
		}

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		foreach([[NULL, '2026'], ['1', '2026'], ['2', '2025'], ['3', '2026'], ['-1', '2026'], ['abc', '2026'], ['99999999999999999999', '2026']] as [$asked, $year]) {

			$document = $this->getPhoneDocument($this->renderPage('dossier-de-gestion', AnalyzeLib::TAB_MANAGEMENT_FILE, '2027', ($asked === NULL) ? [] : ['comparison' => $asked]));

			$this->assertTrue(str_starts_with($this->getPhoneText($document->querySelector('.util-table-compare > thead .dropdown-toggle')), $year), var_export($asked, TRUE).' : comparé à '.$year);

		}

	}

	private function renderPage(string $path, string $tab, string $year, array $input): string {

		$eUser = \user\User::model()
			->select(\user\User::getSelection())
			->whereEmail('decor.f5.admin@example.org')
			->get();

		$request = 'overview/index';

		$thrown = $this->replayPage($request, '/@/etats-financiers/{view}', 'GET', $eUser, $input + [
			'view' => $path,
			'financialYear' => (string)$this->financialYearByYear($year)['id'],
			'structure' => (string)self::STRUCTURE,
		]);

		if($this->assertTrue($thrown instanceof \ViewAction, $path.' s\'ouvre : '.get_class($thrown).' '.$thrown->getMessage()) === FALSE) {
			return '';
		}

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown);

		$this->assertEquals($tab, $data->view, $path.' : son écran');

		$view = $this->getView($request, $tab);

		$template = new \ReflectionMethod(\View::class, 'getTemplate')->invoke($view);
		$template->setData($data);

		$level = ob_get_level();
		ob_start();

		try {
			new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $data, $template);
		} finally {

			$html = '';

			while(ob_get_level() > $level) {
				$html = ob_get_clean().$html;
			}

		}

		return $html;

	}

}
?>
