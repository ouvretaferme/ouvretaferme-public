<?php
namespace util;

require_once __DIR__.'/AjaxNodeFixture.php';

/**
 * `Lime.History.returned` dit à un écran qui choisit où il s'ouvre, le repère d'un sujet du forum par exemple, si la page
 * a déjà été affichée. Il se lit à `navigation.wakeup`.
 *
 * Lancement : dev/test package=util file=HistoryReturned
 */
class HistoryReturnedTest extends \Test {

	use AjaxNodeFixture;

	public function testOnlyThePageComeBackToIsReturned(): void {

		$this->assertEquals(
			['link' => FALSE, 'back' => TRUE, 'next' => FALSE],
			$this->play('
				const show = async query => {
					Lime.History.returned = null;
					query.fetch();
					await wait(0);
					requests.at(-1).answer({__context: "new"});
					await wait(0);
					return Lime.History.returned;
				};

				const link = await show(new Ajax.Navigation(form).url("/clients"));

				const query = new Ajax.Navigation(form);
				query.headers.set("x-requested-history", 1);
				const back = await show(query.url("/page").skipHistory());

				const next = await show(new Ajax.Navigation(form).url("/ventes"));

				return {link, back, next};
			')
		);

	}

	/** Une fenêtre s'ouvre sur la page, qui ne redevient pas neuve. */
	public function testAPanelLeavesThePageReturned(): void {

		$this->assertEquals(
			['returned' => TRUE],
			$this->play('
				Lime.History.returned = true;
				new Ajax.Navigation(form).url("/client/1").fetch();
				await wait(0);
				requests.at(-1).answer({__context: "layer"});
				await wait(0);

				return {returned: Lime.History.returned};
			')
		);

	}

}
?>
