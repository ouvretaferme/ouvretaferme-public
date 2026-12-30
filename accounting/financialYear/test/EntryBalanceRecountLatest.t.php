<?php
namespace financialYear;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * Le bilan d'entrée se recompte à chaque valeur saisie. Ses totaux sont ceux de la dernière, quel que soit l'ordre des
 * réponses, et ceux d'un écran quitté ne s'affichent pas dans celui qui l'a remplacé.
 *
 * Sans base, et sur un formulaire réduit à une valeur, celui du produit partant des comptes de l'exercice précédent. Les
 * totaux passent par l'interface.
 *
 * Lancement : dev/test package=financialYear file=EntryBalanceRecountLatest
 */
class EntryBalanceRecountLatestTest extends \Test {

	use \util\ScreenNodeFixture;

	public function testTotalsAreTheOnesOfTheLastValue(): void {

		$this->assertEquals([['100', '250'], '250,00'], $this->play('
			open(screens.first);
			changeAmount("100");
			changeAmount("250");
			await answer(1, answers.last);
			await answer(0, answers.first);
			return [requests.map(({body}) => body.get("amount[vat]")), getDebit()];
		'), 'les totaux du premier montant, arrivés après, ne remplacent pas ceux du dernier');

	}

	public function testTotalsStayWithTheirScreen(): void {

		$this->assertEquals([''], $this->play('
			open(screens.first);
			changeAmount("100");
			open(screens.second);
			await answer(0, answers.first);
			return [getDebit()];
		'), 'le recompte d\'un exercice quitté n\'écrit pas ses totaux dans celui ouvert depuis');

	}

	private function play(string $scenario): ?array {

		$form = new \util\FormUi();

		$getScreen = function(int $id) use($form): string {

			$h = $form->openAjax('/financialYear/:doOpen', ['id' => 'financial-year-open']);
				$h .= $form->hidden('id', $id);
				$h .= '<table data-entry-balance-recount="/financialYear/:doEntryBalanceMissing">';
					$h .= '<tbody><tr><td>'.$form->number('amount[vat]').'</td></tr></tbody>';
					$h .= '<tbody id="entry-balance-totals"></tbody>';
				$h .= '</table>';
			$h .= $form->close();

			return $h;

		};

		$getAnswer = fn(float $amount): array => $this->getAnswer(fn(\AjaxTemplate $t) => $t->qs('#entry-balance-totals')->innerHtml(new EntryBalanceUi()->getTotals(['debit' => $amount, 'credit' => $amount])));

		return $this->playScreen(
			['accounting/financialYear/static/js/financialYear.js'],
			['first' => $getScreen(PHP_INT_MAX), 'second' => $getScreen(PHP_INT_MAX - 1)],
			['first' => $getAnswer(100.0), 'last' => $getAnswer(250.0)],
			'
				const changeAmount = amount => {
					type(get(`[name="amount[vat]"]`), amount);
					leave(get(`[name="amount[vat]"]`));
				};

				const getDebit = () => document.querySelector("#entry-balance-totals .text-end")?.textContent ?? "";
			'.$scenario
		);

	}

}
?>
