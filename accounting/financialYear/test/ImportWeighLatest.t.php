<?php
namespace financialYear;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * L'import d'un FEC dit en tête, à chaque réponse, ce qu'il écrira. Ce résumé est celui des dernières réponses, quel que
 * soit l'ordre dans lequel le serveur les rend, et celui d'un lot remplacé ne s'affiche pas sur le suivant.
 *
 * Sans base, et sur un parcours réduit à un journal et à l'étape de la banque, celui du produit partant des fichiers lus.
 *
 * Lancement : dev/test package=financialYear file=ImportWeighLatest
 */
class ImportWeighLatestTest extends \Test {

	use \util\ScreenNodeFixture;

	public function testWeighIsTheOneOfTheLastChoice(): void {

		$this->assertEquals([['BQ', 'VE'], '2 journaux'], $this->play('
			choose(get("select"), "BQ");
			choose(get("select"), "VE");
			await answer(1, answers.last);
			await answer(0, answers.first);
			return [getAsked("journals[1]"), getWeigh()];
		'), 'le résumé du premier journal choisi, arrivé après, ne remplace pas celui du dernier');

	}

	// Le parcours répond de lui-même au rapprochement en arrivant à cette étape
	public function testBankStepIsWeighed(): void {

		$this->assertEquals([['', '1'], '2 journaux'], $this->play('
			choose(get("select"), "BQ");
			run(null, "FinancialYearImportTunnel.goTo(2, false)");
			await answer(1, answers.last);
			await answer(0, answers.first);
			return [getAsked("rapprochementAtteint"), getWeigh()];
		'), 'le résumé compte le rapprochement dès que l\'étape de la banque s\'ouvre');

	}

	public function testWeighStaysWithItsFiles(): void {

		$this->assertEquals(['aucun journal'], $this->play('
			choose(get("select"), "BQ");
			open(screens.tunnel);
			await answer(0, answers.first);
			return [getWeigh()];
		'), 'le résumé des fichiers remplacés ne s\'affiche pas sur les nouveaux');

	}

	private function play(string $scenario): ?array {

		$form = new \util\FormUi();

		$getWeigh = fn(string $content): string => '<div id="fec-import-weigh">'.$content.'</div>';

		$h = '<div class="onboarding" data-step="1" onrender="FinancialYearImportTunnel.start(this)">';
			$h .= $getWeigh('aucun journal');
			$h .= $form->openAjax('/financialYear/fec:doImport', ['id' => 'fec-import', 'data-weigh' => '/financialYear/fec:weigh']);
				$h .= '<div class="onboarding-step" data-step="1">'.$form->select('journals[1]', ['BQ' => 'BQ', 'VE' => 'VE']).'</div>';
				$h .= '<div class="onboarding-step" data-step="2">'.$form->hidden('rapprochementAtteint', '').'</div>';
			$h .= $form->close();
		$h .= '</div>';

		$getAnswer = fn(string $content): array => $this->getAnswer(fn(\AjaxTemplate $t) => $t->qs('#fec-import-weigh')->outerHtml($getWeigh($content)));

		return $this->playScreen(
			['main/main/static/js/onboarding.js', 'accounting/financialYear/static/js/importTunnel.js'],
			['tunnel' => $h],
			['first' => $getAnswer('1 journal'), 'last' => $getAnswer('2 journaux')],
			'
				const getAsked = name => requests.map(({body}) => body.get(name));
				const getWeigh = () => get("#fec-import-weigh").textContent;

				open(screens.tunnel);
			'.$scenario
		);

	}

}
?>
