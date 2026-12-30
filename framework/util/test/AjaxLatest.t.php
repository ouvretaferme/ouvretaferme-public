<?php
namespace util;

require_once __DIR__.'/AjaxNodeFixture.php';

/**
 * `Ajax.Query.latest()` : de plusieurs demandes sous la même clé, seule la dernière s'affiche, quel que soit l'ordre des
 * réponses. Une demande dépassée ne montre ni sa réponse ni sa panne, et ne dit rien à qui l'a faite. Le verrou qu'elle
 * cède à la suivante se joue dans `AjaxLock.t.php`.
 *
 * `Ajax.Navigation.follow()` : de plusieurs liens suivis, seule la page du dernier s'affiche, et un lien dépassé quitte son
 * attente à l'arrivée de sa réponse.
 *
 * Lancement : dev/test package=util file=AjaxLatest
 */
class AjaxLatestTest extends \Test {

	use AjaxNodeFixture;

	public function testLastAskIsShownWhateverTheOrderOfTheAnswers(): void {

		$this->assertEquals(
			['last' => 12, 'late' => 12, 'told' => [12]],
			$this->play('
				ask("total", 1);
				ask("total", 12);

				requests[1].answer(show(12));
				await wait(0);
				const last = total.value;

				requests[0].answer(show(1));
				await wait(0);

				return {last: last, late: total.value, told: told};
			'),
			'la réponse de la première demande, venue après l\'autre, ne remplace rien et ne rappelle pas l\'appelant'
		);

	}

	public function testFailureOfAFormerAskIsNotTold(): void {

		$this->assertEquals(
			['late' => [123], 'last' => [123, 'panne 1234']],
			$this->play('
				ask("total", 1);
				ask("total", 12);
				ask("total", 123);

				requests[2].answer(show(123));
				await wait(0);

				requests[0].begin(500);
				requests[0].end("Fatal error");
				requests[1].cut();
				await wait(0);
				const late = [...told];

				ask("total", 1234);
				requests[3].cut();
				await wait(0);

				return {late: late, last: told};
			'),
			'une erreur du serveur et une coupure en retard ne disent rien, celle de la dernière demande se dit'
		);

	}

	public function testLateAnswerKeepsTheRefusalOfTheLastAsk(): void {

		$this->assertEquals(
			['last' => TRUE, 'late' => TRUE],
			$this->play('
				ask("total", 1, {node: form});
				ask("total", "douze", {node: form});

				requests[1].answer(refuse());
				await wait(0);
				const last = total.refused;

				requests[0].answer(show(1));
				await wait(0);

				return {last: last, late: total.refused};
			'),
			'le refus de la dernière saisie reste affiché quand la réponse d\'avant arrive'
		);

	}

	/** Les scripts d'une réponse se chargent après sa lecture : une autre demande a le temps de partir et de répondre. */
	public function testAnswerWaitingForItsScriptIsOutdated(): void {

		$this->assertEquals(
			['loading' => NULL, 'last' => 12, 'late' => 12, 'told' => [12]],
			$this->play('
				ask("total", 1);
				requests[0].answer(withScript(show(1)));
				await wait(0);
				const loading = total.value;

				ask("total", 12);
				requests[1].answer(show(12));
				await wait(0);
				const last = total.value;

				scripts[0].onload();
				await wait(10);

				return {loading: loading, last: last, late: total.value, told: told};
			'),
			'une réponse dont le script finit de se charger après la réponse suivante ne la remplace pas'
		);

	}

	public function testDelaySendsOnlyWhatIsTypedLast(): void {

		$this->assertEquals(
			['before' => [], 'sent' => ['value=123'], 'total' => 123],
			$this->play('
				ask("total", 1, {delay: 300});
				await wait(100);
				ask("total", 12, {delay: 300});
				await wait(100);
				ask("total", 123, {delay: 300});

				await wait(299);
				const before = requests.map(({body}) => body);

				await wait(1);
				requests[0].answer(show(123));
				await wait(1000);

				return {before: before, sent: requests.map(({body}) => body), total: total.value};
			'),
			'trois frappes à 100 ms l\'une de l\'autre n\'envoient qu\'une requête, 300 ms après la dernière'
		);

	}

	/** Le total d'avant ne s'affiche pas sous une saisie déjà changée. */
	public function testAnswerThatComesDuringTheDelayIsOutdated(): void {

		$this->assertEquals(
			['typing' => NULL, 'total' => 12, 'told' => [12]],
			$this->play('
				ask("total", 1);
				ask("total", 12, {delay: 300});

				requests[0].answer(show(1));
				await wait(299);
				const typing = total.value;

				await wait(1);
				requests[1].answer(show(12));
				await wait(0);

				return {typing: typing, total: total.value, told: told};
			'),
			'la demande d\'avant est dépassée dès la frappe, pas à l\'envoi de la suivante'
		);

	}

	public function testKeysDoNotOutdateEachOther(): void {

		$this->assertEquals(
			['told' => [2, 1]],
			$this->play('
				ask("total", 1);
				ask("deposit", 2);

				requests[1].answer(show(2));
				await wait(0);
				requests[0].answer(show(1));
				await wait(0);

				return {told: told};
			'),
			'deux demandes de clés différentes s\'affichent toutes les deux'
		);

	}

	public function testCancelledAskShowsNothing(): void {

		$this->assertEquals(
			['sent' => ['value=2', 'value=3'], 'cancelled' => NULL, 'total' => 3, 'told' => [3]],
			$this->play('
				ask("total", 1, {delay: 300});
				Ajax.Query.cancel("total");
				await wait(300);

				ask("total", 2);
				Ajax.Query.cancel("total");
				requests[0].answer(show(2));
				await wait(0);
				const cancelled = total.value;

				ask("total", 3);
				requests[1].answer(show(3));
				await wait(0);

				return {sent: requests.map(({body}) => body), cancelled: cancelled, total: total.value, told: told};
			'),
			'annulée avant son départ, une demande ne part pas ; annulée après, elle ne s\'affiche pas ; la suivante s\'affiche'
		);

	}

	/** Le panneau qu'on ferme emporte le formulaire, et une réponse écrirait sur la page d'en dessous. */
	public function testAskOfAClosedScreenShowsNothing(): void {

		foreach([
			'le formulaire de la demande' => ['new Ajax.Query(form)', 'form', [NULL, []]],
			'le bloc que trigger() nomme' => ['new Ajax.Query().trigger(form)', 'form', [NULL, []]],
			'le bouton que trigger() nomme, son formulaire restant' => ['new Ajax.Query(form).trigger(button)', 'button', [1, [1]]]
		] as $name => [$query, $closed, $expected]) {

			$this->assertEquals(
				$expected,
				$this->play('
					const button = createNode();

					'.$query.'.latest("total").url("/client/client:getTotal").fetch().then(() => told.push(1));
					'.$closed.'.isConnected = false;

					requests[0].answer(show(1));
					await wait(0);

					return [total.value, told];
				'),
				'a quitté la page : '.$name
			);

		}

	}

	/** Ce qui compte les requêtes en vol (`MainJuiciness`) attend une fin pour chaque départ. */
	public function testOutdatedAskSaysItsEnd(): void {

		$this->assertEquals(
			['sent' => 3, 'ended' => [FALSE, FALSE, FALSE]],
			$this->play('
				ask("total", 1, {node: form});
				ask("total", 12, {node: form});
				ask("total", 123, {node: form});

				requests[2].answer(show(123));
				await wait(0);
				requests[0].answer(show(1));
				requests[1].cut();
				await wait(0);

				const getEvents = name => form.events.filter(({type}) => type === name);

				return {sent: getEvents("ajaxBeforeFetch").length, ended: getEvents("ajaxAfterFetch").map(({detail}) => detail.failed)};
			'),
			'chaque requête partie finit, et aucune ne se dit en échec, même celle dont la réponse s\'est perdue'
		);

	}

	/** Deux lignes d'une liste cliquées coup sur coup ouvrent la même fenêtre : la première l'emporterait en répondant après. */
	public function testLastLinkFollowedIsShown(): void {

		$this->assertEquals(
			['last' => 12, 'late' => 12],
			$this->play('
				press("a[href]", createNode());
				press("a[href]", createNode());

				requests[1].answer(show(12));
				await wait(0);
				const last = total.value;

				requests[0].answer(show(1));
				await wait(0);

				return {last: last, late: total.value};
			'),
			'la page du premier lien, venue après celle du second, ne la remplace pas'
		);

		$this->assertEquals(
			['early' => NULL, 'last' => 12],
			$this->play('
				press("a[href]", createNode());
				press("a[href]", createNode());

				requests[0].answer(show(1));
				await wait(0);
				const early = total.value;

				requests[1].answer(show(12));
				await wait(0);

				return {early: early, last: total.value};
			'),
			'venue avant, elle ne s\'affiche pas non plus : la personne agirait sur une page qui va changer sous ses yeux'
		);

	}

	public function testSameLinkIsFollowedOnce(): void {

		$this->assertEquals(
			['clicks' => ['sent', 'LOCK_FAILED'], 'sent' => 1, 'total' => 1],
			$this->play('
				const link = createNode();
				const clicks = [press("a[href]", link), press("a[href]", link)];

				requests[0].answer(show(1));
				await wait(0);

				return {clicks: clicks, sent: requests.length, total: total.value};
			'),
			'un double-clic n\'envoie qu\'une demande, et sa réponse s\'affiche'
		);

	}

	/** Le premier lien, recliqué, redevient le dernier. */
	public function testLinkFollowedAgainIsTheLast(): void {

		$this->assertEquals(
			['clicks' => ['sent', 'sent', 'sent'], 'total' => 3],
			$this->play('
				const link = createNode();
				const clicks = [press("a[href]", link), press("a[href]", createNode()), press("a[href]", link)];

				requests[2].answer(show(3));
				await wait(0);
				requests[1].answer(show(2));
				requests[0].answer(show(1));
				await wait(0);

				return {clicks: clicks, total: total.value};
			'),
			'revenir au premier lien le redemande et l\'affiche'
		);

	}

	public function testDownloadDoesNotOvertakeThePage(): void {

		$this->assertEquals(
			['total' => 1],
			$this->play('
				press("a[href]", createNode());
				press("a[href]", Object.assign(createNode(), {dataset: {ajaxDownload: "releve.pdf"}}));

				requests[0].answer(show(1));
				await wait(0);

				return {total: total.value};
			'),
			'un fichier demandé pendant qu\'une page se charge ne l\'écarte pas'
		);

	}

	public function testOvertakenLinkStopsWaiting(): void {

		$this->assertEquals(
			['waiting' => TRUE, 'answered' => FALSE],
			$this->play('
				const link = createButton({waiter: ""});
				link.matches = () => false;

				press("a[href]", link);
				press("a[href]", createNode());
				const waiting = link.classList.contains("click-waiting");

				requests[1].answer(show(12));
				requests[0].answer(show(1));
				await wait(0);

				return {waiting: waiting, answered: link.classList.contains("click-waiting")};
			'),
			'un lien dépassé par un autre ne reste pas en attente'
		);

	}

	public function testOutdatedAskTakesItsHourglassAway(): void {

		$this->assertEquals(
			['sent' => 2, 'shown' => []],
			$this->play('
				const shown = [];

				body.insertAdjacentHTML = (position, html) => shown.push(html);

				const askWithHourglass = delay => new Ajax.Query().latest("total", delay).url("/client/client:getTotal").waiter(10, 1000).fetch();

				askWithHourglass(0);
				askWithHourglass(300);
				ask("total", 1);

				requests[0].answer(show(0));
				await wait(2000);

				return {sent: requests.length, shown: shown};
			'),
			'le sablier d\'une demande dépassée ne vient pas, qu\'elle soit partie ou qu\'elle attende la fin de la frappe'
		);

	}

}
?>
