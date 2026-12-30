<?php
namespace learning;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * « Ouvrir à une promotion » annonce, à chaque case et à chaque date, qui recevra l'e-mail à l'enregistrement. L'annonce
 * est celle des dernières promotions cochées, quel que soit l'ordre des réponses.
 *
 * Sans base : la formation et ses promotions sont faites à la main, le panneau et l'annonce passent par l'interface.
 *
 * Lancement : dev/test package=learning file=SharePreviewLatest
 */
class SharePreviewLatestTest extends \Test {

	use \util\ScreenNodeFixture;

	public function testAnnounceIsTheOneOfTheLastBox(): void {

		$getSection = fn(int $id): \structure\Section => new \structure\Section(['id' => $id, 'name' => 'Promotion '.$id, 'status' => \structure\Section::OPEN]);

		$getShare = fn(int $id): Share => new Share([
			'section' => $getSection($id), 'opensAt' => '2026-12-01', 'dueAt' => NULL, 'announcedAt' => NULL, 'targets' => 3
		]);

		$eCourse = new Course([
			'id' => PHP_INT_MAX, 'type' => Course::ONLINE, 'lessons' => 4, 'targets' => 0,
			'community' => new \structure\Structure(['id' => PHP_INT_MAX, 'type' => \structure\Structure::COMMUNITY, 'communityType' => \structure\Structure::EDUCATION])
		]);

		$panel = new ShareUi()->share(
			$eCourse,
			new \Collection(),
			new \Collection(array_map(fn(int $id) => $getSection($id)->merge(['learners' => 3, 'eShare' => $getShare($id)]), [1, 2])),
			new \Collection()
		);

		$getAnswer = fn(int ...$sections): array => $this->getScreenAnswer('learning/course', 'doSharePreview', ['e' => $eCourse, 'cShare' => new \Collection(array_map($getShare, $sections))]);

		$this->assertEquals([['2026-12-01', '2026-12-01'], [TRUE, TRUE]], $this->playScreen(
			['main/learning/static/js/learning.js'],
			['share' => $panel->dialogOpen.$panel->body.$panel->dialogClose],
			['one' => $getAnswer(1), 'two' => $getAnswer(1, 2)],
			'
				open(screens.share);
				click(get(`[name="section[]"][value="1"]`));
				click(get(`[name="section[]"][value="2"]`));
				await answer(1, answers.two);
				await answer(0, answers.one);

				const {body} = requests[1];
				const weigh = get("#learning-share-weigh").textContent;

				return [[body.get("opensAt[1]"), body.get("opensAt[2]")], [weigh.includes("Promotion 1"), weigh.includes("Promotion 2")]];
			'
		), 'l\'annonce à une seule promotion, arrivée après, ne remplace pas celle aux deux, demandée avec les ouvertures que les cases posent');

	}

}
?>
