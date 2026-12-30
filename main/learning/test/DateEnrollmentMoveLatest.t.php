<?php
namespace learning;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * « Déplacer vers une autre date » redessine ce qui suit la date choisie. Ce qui se lit est la réponse à la dernière date,
 * quel que soit l'ordre des réponses, et un prix changé avant cette réponse, qui le remplace, ne se redemande pas.
 *
 * Sans base, et sur un formulaire réduit à la date et au prix, celui du produit partant des dates, des places et du
 * financement de la formation.
 *
 * Lancement : dev/test package=learning file=DateEnrollmentMoveLatest
 */
class DateEnrollmentMoveLatestTest extends \Test {

	use \util\ScreenNodeFixture;

	public function testDetailIsTheOneOfTheLastDate(): void {

		$this->assertEquals([['2', '3'], '90'], $this->play('
			click(getDate(2));
			click(getDate(3));
			await answer(1, answers.march);
			await answer(0, answers.february);
			return [requests.map(({body}) => body.get("date")), get(`[name="price"]`).value];
		'), 'le prix de février, arrivé après, ne remplace pas celui de mars');

	}

	public function testPriceWaitsForTheDate(): void {

		$this->assertEquals([1, ['60']], $this->play('
			click(getDate(2));
			changePrice("50");
			const asked = requests.length;
			await answer(0, answers.february);
			changePrice("60");
			return [asked, requests.slice(1).map(({body}) => body.get("price"))];
		'), 'le prix changé avant la réponse ne se demande pas, celui changé après elle se demande');

	}

	public function testPriceIsAskedAfterACut(): void {

		$this->assertEquals(['50'], $this->play('
			click(getDate(2));
			await answer(0, answers.february);
			click(getDate(3));
			await cut(1);
			changePrice("50");
			return requests.slice(2).map(({body}) => body.get("price"));
		'), 'une date restée sans réponse ne retient pas le prix changé ensuite');

	}

	private function play(string $scenario): ?array {

		$form = new \util\FormUi();

		$getDetail = fn(?int $price): string => '<div id="learning-date-enrollment-move-detail" onchange="LearningDate.changeMoveDetail(this)">'.$form->number('price', $price).'</div>';

		$h = $form->openAjax('/learning/dateEnrollment:doMove', ['id' => 'learning-date-enrollment-move']);
			$h .= $form->hidden('id', PHP_INT_MAX);
			$h .= $form->radios('date', [2 => 'février', 3 => 'mars'], NULL, ['callbackRadioAttributes' => fn() => ['oninput' => 'LearningDate.changeMoveDate(this)']]);
			$h .= $getDetail(NULL);
		$h .= $form->close();

		$getAnswer = fn(int $price): array => $this->getAnswer(fn(\AjaxTemplate $t) => $t->qs('#learning-date-enrollment-move-detail')->outerHtml($getDetail($price)));

		return $this->playScreen(
			['main/learning/static/js/learning.js'],
			['move' => $h],
			['february' => $getAnswer(120), 'march' => $getAnswer(90)],
			'
				const getDate = date => get(`[name="date"][value="${date}"]`);

				const changePrice = price => {
					type(get(`[name="price"]`), price);
					leave(get(`[name="price"]`));
				};

				open(screens.move);
			'.$scenario
		);

	}

}
?>
