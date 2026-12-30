<?php
namespace overview;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Le bilan d'une association, qui n'a pas de modèle : en vue détaillée, les comptes à trois chiffres sortent en total de
 * leurs sous-comptes, en gras, et pas en vue synthétique.
 *
 * La page pose la vue choisie sous `type`, et la vue lisait une autre clé. La route est jouée puis sa vue rendue, sans le
 * gabarit : c'est le passage de l'une à l'autre qui est éprouvé.
 *
 * Sur F5, dont l'exercice 2026 passe au plan des associations le temps du cas.
 *
 * Lancement : dev/test package=overview file=DetailedView
 */
class DetailedViewTest extends \account\AccountingTest {

	use \structure\PageReplayFixture;

	const STRUCTURE = \structure\FixtureLib::F5;

	const SUMMARY = 'overview_cell-summary';

	public function testBalanceSheetWithoutModel(): void {

		$eFinancialYear = $this->financialYearByYear('2026');

		// Sans build() : le plan d'un exercice qui porte des écritures ne se change pas, et le décor n'a pas d'association qui en ait
		\financialYear\FinancialYear::model()->update($eFinancialYear, ['plan' => \financialYear\FinancialYear::ASSOCIATION]);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$detailed = $this->renderBalanceSheet($eFinancialYear, ['type' => BalanceSheetLib::VIEW_DETAILED]);
		$basic = $this->renderBalanceSheet($eFinancialYear, []);

		foreach(['détaillée' => $detailed, 'synthétique' => $basic] as $label => $html) {
			$this->assertTrue(str_contains($html, 'overview_line'), $label.' : le bilan porte des lignes');
		}

		$this->assertTrue(str_contains($detailed, 'overview_class-detail'), 'la vue détaillée porte des sous-comptes');
		$this->assertTrue(str_contains($detailed, self::SUMMARY), 'et leurs totaux ressortent');

		$this->assertFalse(str_contains($basic, 'overview_class-detail'), 'la vue synthétique n\'a pas de sous-compte');
		$this->assertFalse(str_contains($basic, self::SUMMARY), 'ni de total à faire ressortir');

	}

	private function renderBalanceSheet(\financialYear\FinancialYear $eFinancialYear, array $input): string {

		$eUser = \user\User::model()
			->select(\user\User::getSelection())
			->whereEmail('decor.f5.admin@example.org')
			->get();

		$request = 'overview/index';
		$name = '/@/etats-financiers/{view}';

		$thrown = $this->replayPage($request, $name, 'GET', $eUser, $input + [
			'view' => 'bilan',
			'financialYear' => (string)$eFinancialYear['id'],
			'structure' => (string)self::STRUCTURE,
		]);

		if($this->assertTrue($thrown instanceof \ViewAction, 'le bilan s\'ouvre : '.get_class($thrown).' '.$thrown->getMessage()) === FALSE) {
			return '';
		}

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown);

		$this->assertEquals(NULL, $data->model, 'le bilan d\'une association n\'a pas de modèle');

		$view = $this->getView($request, AnalyzeLib::TAB_BALANCE_SHEET);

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
