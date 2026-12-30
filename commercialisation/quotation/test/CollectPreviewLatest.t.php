<?php
namespace quotation;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * Les « Réglages du relevé » d'une collecte montrent ce qu'ils changent aux prix publiés : l'aperçu est celui des derniers
 * réglages, quel que soit l'ordre des réponses, et « Reconstruire le relevé » reste ouvert pendant qu'il se calcule.
 *
 * Sans base : la collecte est faite à la main, le panneau et l'aperçu passent par l'interface.
 *
 * Lancement : dev/test package=quotation file=CollectPreviewLatest
 */
class CollectPreviewLatestTest extends \Test {

	use \util\ScreenNodeFixture;

	public function testPreviewIsTheOneOfTheLastSetting(): void {

		$this->assertEquals([FALSE, TRUE], $this->play('
			change("minimum", "6");
			change("minimum", "8");
			const closed = get(`[type="submit"]`).disabled;
			await answer(1, answers.last);
			await answer(0, answers.first);
			return [closed, get("#quotation-collect-preview").textContent.includes("1,80")];
		'), 'le prix calculé pour six fermes, arrivé après, ne remplace pas celui pour huit, et le bouton du panneau n\'a pas attendu');

	}

	public function testRatioBoxAsksWithTheFieldsItEmpties(): void {

		$this->assertEquals([['', '']], $this->play('
			click(get(`[name="quotationRatio"]`));
			return requests.map(({url}) => new URL(url, "https://www.dev").searchParams).map(asked => [asked.get("ratioHigh"), asked.get("ratioLow")]);
		'), 'décocher « Les écarter aussi » demande l\'aperçu sans facteur');

	}

	private function play(string $scenario): ?array {

		$getCollect = fn(float $price): Collect => new Collect([
			'id' => PHP_INT_MAX, 'answered' => 9, 'createdAt' => '2026-11-01 10:00:00', 'endsAt' => '2026-11-30', 'closedAt' => NULL,
			'organic' => Collect::ALL, 'outside' => FALSE, 'outsideStructures' => 0,
			'minimum' => 5, 'trimLow' => 10, 'trimHigh' => 10, 'ratioHigh' => 3, 'ratioLow' => 3,
			'preview' => ['new' => [], 'removed' => [], 'moved' => [[
				'eQuotation' => new Quotation(['name' => 'Carotte', 'unit' => new \product\Unit(['singular' => 'kg'])]),
				'structuresBefore' => 9, 'structuresAfter' => 9, 'before' => 1.5, 'after' => $price
			]]]
		]);

		$panel = new CollectUi()->rebuildCollect(new \structure\Structure(['id' => PHP_INT_MAX]), $getCollect(1.5));

		$getAnswer = fn(float $price): array => $this->getScreenAnswer('quotation/community', 'previewRebuildCollect', ['eCollect' => $getCollect($price)]);

		return $this->playScreen(
			['commercialisation/quotation/static/js/community.js', 'commercialisation/quotation/static/js/collect.js'],
			['settings' => $panel->dialogOpen.'<div class="panel-body">'.$panel->body.'</div>'.$panel->footer.$panel->dialogClose],
			['first' => $getAnswer(1.6), 'last' => $getAnswer(1.8)],
			'
				const change = (name, value) => {
					type(get(`[name="${name}"]`), value);
					leave(get(`[name="${name}"]`));
				};

				open(screens.settings);
			'.$scenario
		);

	}

}
?>
