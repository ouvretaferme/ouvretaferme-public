<?php
namespace util;

require_once __DIR__.'/AjaxNodeFixture.php';

/**
 * Le verrou d'`Ajax.Query` contre le double envoi : un bouton cliqué reste bloqué jusqu'à ce que la réponse s'affiche, et
 * jusqu'à la page, au retour en arrière ou à la fermeture qu'elle demande. Une fois la réponse arrivée, un autre geste du
 * même bloc part, et seul le même est refusé. Sans réponse, le bouton se rend 10 s après l'envoi, sauf s'il envoie un
 * fichier ou si `data-waiter` dit le travail en cours : il attend alors la réponse.
 *
 * Lancement : dev/test package=util file=AjaxLock
 */
class AjaxLockTest extends \Test {

	use AjaxNodeFixture;

	public function testSecondClickBeforeTheAnswerSendsNothing(): void {

		$this->assertEquals(
			['second' => 'LOCK_FAILED', 'blocked' => TRUE, 'requests' => 1],
			$this->play('
				send(form);
				await wait(6000);

				return {second: send(form), blocked: isBlocked(form), requests: requests.length};
			'),
			'un second clic à 6 s, le premier envoi attendant encore sa réponse'
		);

	}

	/** Le serveur a déjà enregistré le geste, mais sa réponse se lit encore, puis charge les scripts que la page n'a pas. */
	public function testSecondClickBeforeTheAnswerIsShown(): void {

		$this->assertEquals(
			['reading' => ['LOCK_FAILED', TRUE], 'loading' => ['LOCK_FAILED', TRUE], 'shown' => [FALSE, 0], 'requests' => 1, 'next' => 'sent'],
			$this->play('
				send(form);
				await wait(80);
				requests[0].begin();
				await wait(200);
				const reading = [send(form), isBlocked(form)];

				requests[0].end(JSON.stringify(withScript({__instructions: []})));
				await wait(400);
				const loading = [send(form), isBlocked(form)];

				scripts[0].onload();
				await wait(10);

				return {reading: reading, loading: loading, shown: [isBlocked(form), timers.length], requests: requests.length, next: send(form)};
			'),
			'un second clic pendant que la réponse se lit, puis pendant que son script se charge, n\'envoie rien'
		);

	}

	public function testAnswerGivesTheButtonBack(): void {

		$this->assertEquals(
			['waiting' => TRUE, 'answered' => FALSE, 'timers' => 0, 'next' => 'sent'],
			$this->play('
				send(form);
				await wait(7000);
				const waiting = isBlocked(form);

				requests[0].answer({__instructions: []});
				await wait(0);

				return {waiting: waiting, answered: isBlocked(form), timers: timers.length, next: send(form)};
			'),
			'une réponse qui ne demande pas d\'autre page rend le bouton aussitôt, et sa minuterie avec'
		);

	}

	public function testAnswerThatFailsGivesTheButtonBack(): void {

		foreach([
			'une erreur du serveur' => ['fetch()', 500, 'end("Fatal error")'],
			'une erreur coupée' => ['fetch()', 500, 'cut()'],
			'une réponse illisible' => ['fetch()', 200, 'end("<h1>Erreur</h1>")'],
			'une réponse coupée' => ['fetch()', 200, 'cut()'],
			'une réponse aux scripts mal nommés' => ['fetch()', 200, 'end(JSON.stringify(unshowable))'],
			'un téléchargement' => ['download("clients.csv").fetch()', 200, 'end(new Blob(["Jeanne"]))'],
			'un téléchargement coupé' => ['download("clients.csv").fetch()', 200, 'cut()']
		] as $name => [$fetch, $status, $end]) {

			$this->assertEquals(
				['reading' => ['LOCK_FAILED', TRUE], 'ended' => [FALSE, 0], 'locked' => FALSE, 'next' => 'sent'],
				$this->play('
					attempt(() => new Ajax.Query(form).url("/client/client:doCreate").body({id: 1}).'.$fetch.');
					await wait(80);
					requests[0].begin('.$status.');
					await wait(200);
					const reading = [send(form), isBlocked(form)];

					requests[0].'.$end.';
					await wait(0);

					return {
						reading: reading,
						ended: [isBlocked(form), timers.length],
						locked: form.events.findLast(({type}) => type === "ajaxAfterFetch").detail.locked,
						next: send(form)
					};
				'),
				$name.' garde le bouton le temps de se lire, puis le rend'
			);

		}

	}

	/** La réponse d'une demande dépassée (`latest()`) ne s'affiche pas, et son bouton n'attend plus rien. */
	public function testDiscardedAnswerGivesTheButtonBack(): void {

		$this->assertEquals(
			['asked' => TRUE, 'answered' => FALSE, 'total' => NULL, 'timers' => 0],
			$this->play('
				ask("total", 1, {node: form});
				Ajax.Query.cancel("total");
				await wait(80);
				const asked = isBlocked(form);

				requests[0].answer(show(1));
				await wait(0);

				return {asked: asked, answered: isBlocked(form), total: total.value, timers: timers.length};
			'),
			'une réponse que l\'écran n\'affiche pas rend le bouton'
		);

	}

	/** Une saisie revenue à sa valeur d'avant redemande la même chose pendant que la réponse se lit encore. */
	public function testNextAskIsNotRefusedByTheFormerOne(): void {

		$this->assertEquals(
			['waiting' => ['sent', TRUE], 'reading' => ['sent', TRUE], 'loading' => ['sent', TRUE], 'late' => [TRUE, NULL], 'shown' => [FALSE, 1, 0]],
			$this->play('
				ask("total", 1, {node: form});
				await wait(80);
				const waiting = [ask("total", 1, {node: form}), isBlocked(form)];

				requests[1].begin();
				await wait(80);
				const reading = [ask("total", 1, {node: form}), isBlocked(form)];

				requests[2].answer(withScript(show(1)));
				await wait(80);
				const loading = [ask("total", 1, {node: form}), isBlocked(form)];

				requests[0].answer(show(1));
				requests[1].end(JSON.stringify(show(1)));
				scripts[0].onload();
				await wait(10);
				const late = [isBlocked(form), total.value];

				requests[3].answer(show(1));
				await wait(0);

				return {waiting: waiting, reading: reading, loading: loading, late: late, shown: [isBlocked(form), total.value, timers.length]};
			'),
			'la demande suivante part, avant la réponse, pendant qu\'elle se lit et pendant que son script se charge, et garde le bouton jusqu\'à la sienne'
		);

	}

	public function testAskAndSendingOfTheSameForm(): void {

		$this->assertEquals(
			['sending' => 'sent', 'asking' => 'sent', 'second' => 'LOCK_FAILED'],
			$this->play('
				ask("total", 1, {node: form});
				await wait(80);
				const sending = send(form);
				const asking = ask("total", 12, {node: form});

				return {sending: sending, asking: asking, second: send(form)};
			'),
			'un total qui se calcule ne refuse pas l\'envoi du formulaire, ni l\'envoi le calcul, et un second clic reste refusé'
		);

	}

	/** `js()->ajax()` part de la page entière, d'où part aussi la requête dont la réponse le demande. */
	public function testAnswerThatSendsTheSameQueryAgain(): void {

		$this->assertEquals(
			['requests' => 2, 'failed' => FALSE],
			$this->play('
				send(body);
				await wait(80);
				requests[0].answer(withScript({__instructions: [["js", [["ajax", ["POST", "/client/client:doCreate", {id: 1}]]]]]}));
				await wait(0);
				scripts[0].onload();
				await wait(10);

				return {requests: requests.length, failed: body.events.findLast(({type}) => type === "ajaxAfterFetch").detail.failed};
			'),
			'le verrou est rendu quand la réponse s\'affiche, et l\'envoi qu\'elle demande part'
		);

	}

	public function testWithoutAnswerTheButtonComesBackAfterTenSeconds(): void {

		$this->assertEquals(
			['before' => ['LOCK_FAILED', TRUE, 0], 'after' => [FALSE, 1, 'sent']],
			$this->play('
				const announced = () => form.events.filter(({type}) => type === "ajaxUnlock").length;

				send(form);
				await wait(9999);
				const before = [send(form), isBlocked(form), announced()];

				await wait(1);

				return {before: before, after: [isBlocked(form), announced(), send(form)]};
			'),
			'le bouton se rend à 10 s, et `ajaxUnlock` le dit à ce qui montre l\'attente'
		);

	}

	public function testSameQuerySentAgainStartsOver(): void {

		foreach(['fetch' => 'requests', 'xmlHttpRequest' => 'uploads'] as $method => $sent) {

			$this->assertEquals(
				['other' => 'LOCK_FAILED', 'before' => TRUE, 'after' => FALSE],
				$this->play('
					const query = new Ajax.Query(form).url("/client/client:doCreate").body({id: 1});

					query.'.$method.'();
					'.$sent.'[0].upload?.emit("load");
					await wait(80);
					'.$sent.'[0].answer({__instructions: []});
					await wait(20000);

					query.'.$method.'();
					'.$sent.'[1].upload?.emit("load");
					const other = send(form, {id: 2});

					await wait(9999);
					const before = isBlocked(form);

					await wait(1);

					return {other: other, before: before, after: isBlocked(form)};
				'),
				$method.'() : la même requête envoyée une seconde fois refuse un autre envoi avant sa réponse, et garde son bouton dix secondes à partir de ce second envoi'
			);

		}

	}

	public function testLateAnswerKeepsTheButtonOfTheNextSending(): void {

		$this->assertEquals(
			['second' => 'sent', 'late' => TRUE, 'third' => 'LOCK_FAILED', 'answered' => FALSE],
			$this->play('
				send(form);
				await wait(10500);
				const second = send(form);

				await wait(500);
				requests[0].answer({__instructions: []});
				await wait(0);
				const late = isBlocked(form);
				const third = send(form);

				requests[1].answer({__instructions: []});
				await wait(0);

				return {second: second, late: late, third: third, answered: isBlocked(form)};
			'),
			'la réponse du premier envoi, venue à 11 s, laisse bloqué le bouton du second'
		);

	}

	public function testLateAnswerWithAPageIsRenderedDuringTheNextSending(): void {

		$this->assertEquals(
			['requests' => ['POST', 'POST', 'GET'], 'failed' => FALSE, 'third' => 'LOCK_FAILED'],
			$this->play('
				send(form);
				await wait(10500);
				send(form);

				await wait(500);
				requests[0].answer(withScript(redirects.ajaxReload));
				await wait(0);
				scripts[0].onload();
				await wait(10);

				return {
					requests: requests.map(({method}) => method),
					failed: form.events.findLast(({type}) => type === "ajaxAfterFetch").detail.failed,
					third: send(form)
				};
			'),
			'le script et la page que demande la réponse en retard se chargent sans prendre le verrou du second envoi'
		);

	}

	public function testTwoButtonsInTheSameMillisecond(): void {

		$this->assertEquals(
			['sent', 'sent'],
			$this->play('return [send(form), send(createNode())];'),
			'deux gestes partis dans la même milliseconde n\'ont pas le même verrou'
		);

	}

	/** Le brouillon d'un éditeur garde les nœuds de son texte, et leur `data-lock`, d'une page à l'autre. */
	public function testNodeKeptFromAnotherPage(): void {

		$this->assertEquals(
			['kept' => 'sent', 'others' => ['sent', 'sent', 'sent']],
			$this->play('
				send(createNode());
				send(form);

				await wait(60000);
				({Ajax} = load());

				return {kept: send(form), others: [send(createNode()), send(createNode()), send(createNode())]};
			'),
			'le verrou d\'un nœud gardé d\'une autre page n\'est celui d\'aucun nœud de celle-ci'
		);

	}

	public function testFileLongerThanTheLimit(): void {

		$this->assertEquals(
			['uploading' => ['LOCK_FAILED', TRUE], 'before' => TRUE, 'after' => FALSE],
			$this->play('
				upload(form);
				await wait(30000);
				const uploading = [send(form), isBlocked(form)];

				uploads[0].upload.emit("load");
				await wait(9999);
				const before = isBlocked(form);

				await wait(1);

				return {uploading: uploading, before: before, after: isBlocked(form)};
			'),
			'un fichier de 30 s garde son bouton bloqué, qui se rend 10 s après la fin de l\'envoi'
		);

		$this->assertEquals(
			['uploaded' => TRUE, 'answered' => FALSE],
			$this->play('
				upload(form);
				await wait(30000);
				uploads[0].upload.emit("load");
				await wait(2000);
				const uploaded = isBlocked(form);

				uploads[0].answer({__instructions: []});
				await wait(0);

				return {uploaded: uploaded, answered: isBlocked(form)};
			'),
			'la réponse au fichier rend le bouton'
		);

	}

	/** `fetch()` ne dit pas quand le fichier est parti : son bouton attend la réponse, aussi longtemps qu'il faut. */
	public function testFileSentByFetchWaitsForTheAnswer(): void {

		foreach(['["facture.pdf"]' => 'un fichier de 60 s', '["", "facture.pdf"]' => 'un fichier de 60 s, à côté d\'un champ de fichier laissé vide,'] as $files => $name) {

			$this->assertEquals(
				['uploading' => ['LOCK_FAILED', TRUE], 'answered' => FALSE],
				$this->play('
					send(form, createFormData('.$files.'));
					await wait(60000);
					const uploading = [send(form), isBlocked(form)];

					requests[0].answer({__instructions: []});
					await wait(0);

					return {uploading: uploading, answered: isBlocked(form)};
				'),
				$name.' garde son bouton bloqué jusqu\'à la réponse'
			);

		}

		foreach(['[]' => 'sans fichier', '[""]' => 'dont le champ de fichier est laissé vide'] as $files => $name) {

			$this->assertEquals(
				['before' => TRUE, 'after' => FALSE],
				$this->play('
					send(form, createFormData('.$files.'));
					await wait(9999);
					const before = isBlocked(form);

					await wait(1);

					return {before: before, after: isBlocked(form)};
				'),
				'le bouton d\'un formulaire '.$name.' se rend à 10 s'
			);

		}

	}

	/** Le début de la réponse dit que le fichier est parti, et sa suite peut ne jamais venir. */
	public function testFileWhoseAnswerStopsGivesTheButtonBack(): void {

		$this->assertEquals(
			['before' => TRUE, 'after' => FALSE],
			$this->play('
				send(form, createFormData(["facture.pdf"]));
				await wait(60000);
				requests[0].begin();
				await wait(9999);
				const before = isBlocked(form);

				await wait(1);

				return {before: before, after: isBlocked(form)};
			'),
			'le bouton d\'un fichier se rend 10 s après une réponse commencée et jamais finie'
		);

	}

	public function testUploadThatFailsBeforeLeavingKeepsNoLock(): void {

		$this->assertEquals(
			['uploads' => 0, 'blocked' => FALSE, 'next' => 'sent'],
			$this->play('
				upload(form, "http://");
				await wait(0);

				return {uploads: uploads.length, blocked: isBlocked(form), next: send(form)};
			'),
			'une adresse que le navigateur refuse ne laisse pas le bouton bloqué'
		);

	}

	/**
	 * Le double clic le plus courant : le serveur a déjà enregistré le geste, et la page que sa réponse demande n'est pas
	 * encore là.
	 */
	public function testDoubleClickBeforeThePage(): void {

		foreach(['ajaxReload', 'ajaxNavigation'] as $redirect) {

			$this->assertEquals(
				['second' => 'LOCK_FAILED', 'blocked' => TRUE, 'writes' => 1, 'arrived' => FALSE, 'next' => 'sent'],
				$this->play('
					send(form);
					await wait(80);
					requests[0].answer(redirects.'.$redirect.');

					await wait(170);
					const second = send(form);
					const blocked = isBlocked(form);
					const writes = requests.filter(({method}) => method === "POST").length;

					await wait(250);
					requests[1].answer({__instructions: []});
					await wait(0);

					return {second: second, blocked: blocked, writes: writes, arrived: isBlocked(form), next: send(form)};
				'),
				$redirect.' : un second clic à 250 ms n\'envoie rien, et la page arrivée à 500 ms rend le bouton'
			);

		}

		foreach(['http', 'location', 'parentLocation'] as $redirect) {

			$this->assertEquals(
				['second' => 'LOCK_FAILED', 'writes' => 1, 'left' => ['https://www.dev/clients']],
				$this->play('
					send(form);
					await wait(80);
					requests[0].answer(redirects.'.$redirect.');

					await wait(170);

					return {second: send(form), writes: requests.length, left: left};
				'),
				$redirect.' : un second clic à 250 ms n\'envoie rien, le navigateur quittant la page'
			);

		}

	}

	/** Une création referme son panneau par un retour en arrière, et son bouton reste sous les yeux jusque-là. */
	public function testDoubleClickBeforeTheReturn(): void {

		$this->assertEquals(
			['second' => 'LOCK_FAILED', 'blocked' => TRUE, 'left' => [-1], 'writes' => 1, 'returned' => FALSE, 'next' => 'sent'],
			$this->play('
				Lime.History.pushLayer({id: "panel-client-create"}, () => {}, "/client/client:create");
				send(form);
				await wait(80);
				requests[0].answer(redirects.moveHistory);

				await wait(170);
				const second = send(form);
				const blocked = isBlocked(form);

				listeners.popstate({state: 1});
				await wait(0);

				return {second: second, blocked: blocked, left: left, writes: requests.length, returned: isBlocked(form), next: send(form)};
			'),
			'un second clic à 250 ms n\'envoie rien, et le retour en arrière rend le bouton'
		);

	}

	/**
	 * Un panneau ouvert par un lien se ferme au retour en arrière du navigateur. Un clic fait pendant que la réponse
	 * s'affiche passe avant ce retour, quand rien n'a encore bougé à l'écran.
	 */
	public function testDoubleClickBeforeThePanelCloses(): void {

		foreach([
			'la réponse affichée' => 'redirects.closePanel',
			'une réponse dont la suite échoue' => '{__instructions: [["js", [["closePanel", ["#panel-client-create"]]]], ["package", "client", [["unknown", []]]]]}'
		] as $name => $answer) {

			$this->assertEquals(
				[
					'second' => 'LOCK_FAILED', 'writes' => 1, 'left' => [-1],
					'waiting' => ['blocked' => TRUE, 'inert' => FALSE],
					'closing' => ['blocked' => FALSE, 'inert' => TRUE]
				],
				$this->play('
					const getState = () => ({blocked: isBlocked(form), inert: panel.window.inert});

					Lime.Panel.layer(panel, "navigation");
					send(form);
					await wait(80);
					requests[0].answer('.$answer.');
					await wait(0);
					const second = send(form);
					const waiting = getState();

					listeners.popstate({state: 1});
					await wait(0);

					return {second: second, writes: requests.length, left: left, waiting: waiting, closing: getState()};
				'),
				'un second clic entre '.$name.' et le retour n\'envoie rien, et la fenêtre ne reçoit plus rien quand le bouton se rend'
			);

		}

	}

	/** L'écran que la réponse redessine sous le panneau n'attend pas qu'il se ferme. */
	public function testAnswerIsShownBeforeThePanelCloses(): void {

		$this->assertEquals(
			['shown' => ['Le client a été créé.', 'Son numéro est le 12.'], 'inert' => FALSE],
			$this->play('
				Lime.Panel.layer(panel, "navigation");
				send(form);
				await wait(80);
				requests[0].answer(redirects.closePanel);
				await wait(0);

				return {shown: shown, inert: panel.window.inert};
			'),
			'ce qui suit la fermeture dans la réponse s\'exécute dans son ordre, avant le retour en arrière'
		);

	}

	/**
	 * Un panneau rendu seul, après F5 ou par son adresse, quitte la page en se fermant : elle se recharge, ou la précédente
	 * vient par une requête, et il reste sous les yeux pendant ce temps.
	 */
	public function testDoubleClickBeforeThePageUnderAPanelAlone(): void {

		foreach(['closePanel', 'moveHistory'] as $redirect) {

			foreach(['1' => 'reload', 'null' => 'https://www.dev/clients'] as $state => $page) {

				$this->assertEquals(
					['answered' => 'LOCK_FAILED', 'returned' => 'LOCK_FAILED', 'left' => [-1, $page], 'limit' => FALSE],
					$this->play('
						Lime.Panel.layer(panel, "html");
						send(form);
						await wait(80);
						requests[0].answer(redirects.'.$redirect.');
						await wait(170);
						const answered = send(form);

						location.href = "https://www.dev/clients";
						listeners.popstate({state: '.$state.'});
						await wait(250);
						const returned = send(form);

						await wait(9500);

						return {
							answered: answered,
							returned: returned,
							left: [...left, ...requests.slice(1).map(({url}) => url)],
							limit: isBlocked(form)
						};
					'),
					$redirect.', '.$page.' : un second clic après la réponse puis après le retour n\'envoie rien, et le bouton se rend à 10 s si la page ne vient pas'
				);

			}

		}

	}

	/** La page demandée peut en demander une autre à son tour. */
	public function testDoubleClickBeforeTheLastPage(): void {

		foreach(['ajaxReload', 'ajaxNavigation'] as $redirect) {

			$this->assertEquals(
				['second' => 'LOCK_FAILED', 'writes' => 1, 'arrived' => FALSE],
				$this->play('
					send(form);
					requests[0].answer(redirects.'.$redirect.');
					await wait(80);
					requests[1].answer(redirects.ajaxNavigation);

					await wait(170);
					const second = send(form);
					const writes = requests.filter(({method}) => method === "POST").length;

					requests[2].answer({__instructions: []});
					await wait(0);

					return {second: second, writes: writes, arrived: isBlocked(form)};
				'),
				$redirect.' : un second clic à 250 ms n\'envoie rien, et la dernière page rend le bouton'
			);

		}

	}

	/** `ajaxUnlock` retire ce qui montre l'attente. */
	public function testPendingLastsFromTheScriptsToThePage(): void {

		$this->assertEquals(
			['loading' => [TRUE, 0], 'arrived' => [FALSE, 1]],
			$this->play('
				const getState = () => [isBlocked(form), form.events.filter(({type}) => type === "ajaxUnlock").length];

				send(form);
				await wait(80);
				requests[0].answer(withScript(redirects.ajaxReload));
				await wait(400);
				scripts[0].onload();
				await wait(10);
				const loading = getState();

				requests[1].answer({__instructions: []});
				await wait(0);

				return {loading: loading, arrived: getState()};
			'),
			'une réponse qui charge un script puis une page montre son attente jusqu\'à la page'
		);

	}

	/** Le second glisser d'une frise part du même bloc que le premier, avec un autre contenu : refusé, il serait perdu. */
	public function testAnotherContentLeavesBeforeThePage(): void {

		$this->assertEquals(
			['unanswered' => 'LOCK_FAILED', 'same' => 'LOCK_FAILED', 'other' => 'sent', 'writes' => 2],
			$this->play('
				send(form);
				await wait(40);
				const unanswered = send(form, {id: 2});

				requests[0].answer(redirects.ajaxReload);
				await wait(170);
				const same = send(form);
				const other = send(form, {id: 2});

				return {unanswered: unanswered, same: same, other: other, writes: requests.filter(({method}) => method === "POST").length};
			'),
			'un autre contenu attend la réponse au premier envoi, puis part sans attendre la page'
		);

		$this->assertEquals(
			['other' => 'sent', 'failed' => FALSE, 'blocked' => TRUE],
			$this->play('
				send(form);
				await wait(80);
				requests[0].begin();
				await wait(200);
				const other = send(form, {id: 2});

				requests[0].end(JSON.stringify(withScript({__instructions: []})));
				await wait(0);
				scripts[0].onload();
				await wait(10);

				return {other: other, failed: form.events.findLast(({type}) => type === "ajaxAfterFetch").detail.failed, blocked: isBlocked(form)};
			'),
			'il part aussi pendant que la réponse se lit, et cette réponse s\'affiche en laissant son bouton bloqué'
		);

	}

	/** Deux retours arrière partent du même nœud, la page entière, et ne diffèrent que par leur adresse. */
	public function testAnotherAddressLeavesBeforeThePage(): void {

		$this->assertEquals(
			['same' => 'LOCK_FAILED', 'other' => 'sent'],
			$this->play('
				const back = url => attempt(() => new Ajax.Navigation(form).url(url).skipHistory().fetch());

				back("/clients");
				requests[0].answer(redirects.ajaxNavigation);
				await wait(170);

				return {same: back("/clients"), other: back("/ventes")};
			'),
			'le retour arrière suivant, vers une autre adresse, part sans attendre la page du premier'
		);

	}

	/** Un fichier ne se compare pas, au contraire des champs qui l'accompagnent. */
	public function testFileSentAgainBeforeThePage(): void {

		foreach(['["facture.pdf"]' => 'un fichier', '[""]' => 'un champ de fichier laissé vide'] as $files => $name) {

			$this->assertEquals(
				['same' => 'LOCK_FAILED', 'other' => 'sent', 'writes' => 2],
				$this->play('
					send(form, createFormData('.$files.'));
					await wait(80);
					requests[0].answer(redirects.ajaxReload);
					await wait(170);

					return {
						same: send(form, createFormData('.$files.')),
						other: send(form, createFormData('.$files.', "Louise")),
						writes: requests.filter(({method}) => method === "POST").length
					};
				'),
				'avec '.$name.', le même formulaire est refusé, et un autre part sans attendre la page'
			);

		}

	}

	/** La page du premier geste peut ne jamais arriver : ce qui montrait son attente se retire quand le second part. */
	public function testAnotherSendingGivesTheFirstBack(): void {

		$this->assertEquals(
			['loading' => [], 'taken' => [[FALSE], [], TRUE], 'answered' => FALSE],
			$this->play('
				const [first, second] = [createNode(), createNode()];
				const save = (button, id) => new Ajax.Query(form).trigger(button).url("/client/client:doCreate").body({id: id}).fetch();
				const getUnlocks = button => button.events.filter(({type}) => type === "ajaxUnlock").map(({detail}) => detail.locked);

				save(first, 1);
				requests[0].answer(redirects.ajaxReload);
				await wait(170);
				const loading = getUnlocks(first);

				save(second, 2);
				const taken = [getUnlocks(first), getUnlocks(second), isBlocked(form)];

				requests[2].answer({__instructions: []});
				await wait(0);

				return {loading: loading, taken: taken, answered: isBlocked(form)};
			'),
			'le second envoi rend le premier, et sa réponse rend le bouton sans attendre la page du premier'
		);

	}

	public function testLatePageKeepsTheButtonOfTheNextSending(): void {

		$this->assertEquals(
			['taken' => 1, 'page' => [TRUE, 1], 'third' => 'LOCK_FAILED', 'answered' => FALSE],
			$this->play('
				send(form);
				await wait(80);
				const getUnlocks = () => form.events.filter(({type}) => type === "ajaxUnlock").length;

				requests[0].answer(redirects.ajaxReload);
				await wait(170);
				send(form, {id: 2});
				const taken = getUnlocks();

				await wait(250);
				requests[1].answer({__instructions: []});
				await wait(0);
				const page = [isBlocked(form), getUnlocks()];
				const third = send(form, {id: 3});

				requests[2].answer({__instructions: []});
				await wait(0);

				return {taken: taken, page: page, third: third, answered: isBlocked(form)};
			'),
			'la page du premier envoi, arrivée à 500 ms, laisse bloqué le bouton du second, et ce qui montre son attente'
		);

		$this->assertEquals(
			['first' => TRUE, 'before' => TRUE, 'after' => FALSE],
			$this->play('
				send(form);
				await wait(80);
				requests[0].answer(redirects.ajaxReload);
				await wait(170);
				send(form, {id: 2});

				await wait(9750);
				const first = isBlocked(form);

				await wait(249);
				const before = isBlocked(form);

				await wait(1);

				return {first: first, before: before, after: isBlocked(form)};
			'),
			'les 10 s du premier envoi laissent bloqué le bouton du second, qui se rend aux siennes'
		);

	}

	/**
	 * Le navigateur peut garder la page qu'il quitte, et la rendre telle quelle au retour arrière. Cliqué avant la fin du
	 * chargement de la page, un bouton voit d'abord passer le `pageshow` de ce chargement.
	 */
	public function testBackToThePageGivesTheButtonBack(): void {

		foreach(['http', 'location', 'parentLocation'] as $redirect) {

			$this->assertEquals(
				['leaving' => TRUE, 'loaded' => TRUE, 'back' => FALSE],
				$this->play('
					const show = async persisted => {
						listeners.pageshow?.({persisted: persisted});
						await wait(0);
						return isBlocked(form);
					};

					send(form);
					await wait(80);
					requests[0].answer(redirects.'.$redirect.');
					await wait(170);

					return {leaving: isBlocked(form), loaded: await show(false), back: await show(true)};
				'),
				$redirect.' : la page qui finit de se charger garde le bouton bloqué, et le retour sur la page gardée le rend'
			);

		}

	}

	public function testPageThatFailsGivesTheButtonBack(): void {

		foreach([
			'une page qui ne se charge pas' => 'cut()',
			'une page qui ne s\'affiche pas' => 'answer(unshowable)'
		] as $name => $failure) {

			$this->assertEquals(
				['loading' => TRUE, 'failed' => FALSE],
				$this->play('
					send(form);
					await wait(80);
					requests[0].answer(redirects.ajaxReload);
					await wait(1000);
					const loading = isBlocked(form);

					requests[1].'.$failure.';
					await wait(0);

					return {loading: loading, failed: isBlocked(form)};
				'),
				$name.' rend le bouton'
			);

		}

	}

	/** Le geste est enregistré, et l'écran ne changera plus : le bouton revient sans attendre les 10 s. */
	public function testInstructionThatFailsBeforeTheReturnGivesTheButtonBack(): void {

		$this->assertEquals(
			['blocked' => FALSE, 'next' => 'sent'],
			$this->play('
				send(form);
				await wait(80);
				requests[0].answer({__instructions: [["js", [["toast", [""]]]], ["package", "client", [["unknown", []]]], ["js", [["moveHistory", [-1]]]]]});
				await wait(0);

				return {blocked: isBlocked(form), next: send(form)};
			'),
			'une instruction qui échoue avant le retour en arrière rend le bouton'
		);

	}

	public function testPageThatDoesNotComeGivesTheButtonBackTenSecondsAfterTheClick(): void {

		foreach(['ajaxReload', 'location', 'moveHistory', 'closePanel'] as $redirect) {

			$this->assertEquals(
				['before' => TRUE, 'after' => FALSE],
				$this->play('
					Lime.Panel.layer(panel, "navigation");
					send(form);
					await wait(3000);
					requests[0].answer(redirects.'.$redirect.');

					await wait(6999);
					const before = isBlocked(form);

					await wait(1);

					return {before: before, after: isBlocked(form)};
				'),
				$redirect.' : les 10 s partent du clic et non de la réponse, venue à 3 s'
			);

		}

	}

	/** Un panneau repeint par la page garde son formulaire, et y reçoit d'autres boutons. */
	public function testButtonDisabledByThePageStaysDisabled(): void {

		$this->assertEquals(
			['disabled' => TRUE, 'next' => 'sent'],
			$this->play('
				send(form);
				await wait(80);
				requests[0].answer(redirects.ajaxReload);
				await wait(420);

				form.submits = [createSubmit(true)];
				requests[1].answer({__instructions: []});
				await wait(0);

				return {disabled: isBlocked(form), next: send(form)};
			'),
			'la page arrivée rend le verrou, et laisse désactivé le bouton que le serveur a rendu ainsi'
		);

		$this->assertEquals(
			['sending' => [TRUE, TRUE], 'answered' => [TRUE, FALSE]],
			$this->play('
				const getStates = () => form.submits.map(({disabled}) => disabled);
				form.submits = [createSubmit(true), createSubmit(false)];

				send(form);
				const sending = getStates();

				requests[0].answer({__instructions: []});
				await wait(0);

				return {sending: sending, answered: getStates()};
			'),
			'la réponse rend le bouton que l\'envoi a désactivé, et laisse celui que la page tenait désactivé avant lui'
		);

	}

	/** Une requête lancée par un script n'a pas de nœud à bloquer. */
	public function testQueryWithoutANodeAsksForItsPage(): void {

		$this->assertEquals(
			['requests' => ['POST', 'GET'], 'ended' => TRUE],
			$this->play('
				let ended = false;

				new Ajax.Query().url("/client/client:doCreate").body({id: 1}).fetch().then(() => { ended = true; });
				requests[0].answer(redirects.ajaxReload);
				await wait(0);

				return {requests: requests.map(({method}) => method), ended: ended};
			'),
			'une requête sans nœud demande la page de sa réponse et se termine'
		);

	}

	/**
	 * Le verrou ne désactive ni un lien ni un bouton d'envoi placé hors de son formulaire : leur second clic lui arrive,
	 * et il ne doit rien laisser derrière lui, ni attente sur le bouton, ni brouillon retenu.
	 */
	public function testRefusedClickLeavesNothingWaiting(): void {

		foreach(['[data-ajax]' => ['button', 0], 'a[href]' => ['button', 0], 'form[data-ajax-form]' => ['form', 1]] as $selector => [$node, $drafts]) {

			$this->assertEquals(
				['first' => ['En cours', $drafts], 'answered' => ['Créer', 0], 'second' => 'LOCK_FAILED', 'left' => ['Créer', 0]],
				$this->play('
					const button = createButton({waiter: "En cours"});
					const click = () => press('.json_encode($selector).', '.$node.', button);

					click();
					const first = [button.innerHTML, drafts];

					await wait(80);
					requests[0].answer(redirects.ajaxReload);
					await wait(0);
					const answered = [button.innerHTML, drafts];

					await wait(170);
					const second = click();

					return {first: first, answered: answered, second: second, left: [button.innerHTML, drafts]};
				'),
				$selector.' : recliqué avant la page, le bouton ne garde pas son attente, ni le formulaire son brouillon'
			);

		}

	}

	public function testFailedClickLeavesNothingWaiting(): void {

		foreach(['[data-ajax]' => 'button', 'a[href]' => 'button', 'form[data-ajax-form]' => 'form'] as $selector => $node) {

			foreach([
				'une coupure' => 'cut()',
				'une réponse qui ne s\'affiche pas' => 'answer(unshowable)'
			] as $name => $failure) {

				$this->assertEquals(
					['sent' => 'En cours', 'failed' => ['Créer', 0]],
					$this->play('
						const button = createButton({waiter: "En cours"});
						press('.json_encode($selector).', '.$node.', button);
						const sent = button.innerHTML;

						await wait(80);
						requests[0].'.$failure.';
						await wait(0);

						return {sent: sent, failed: [button.innerHTML, drafts]};
					'),
					$selector.' : '.$name.' rend au bouton son libellé, et au formulaire son brouillon'
				);

			}

		}

	}

	/** Un appelant qui dit lui-même l'échec attend aussi la fin de son geste. */
	public function testFailureThatCannotBeShownReachesTheCaller(): void {

		$this->assertEquals(
			['ended' => TRUE],
			$this->play('
				const query = new Ajax.Query(form).url("/client/client:doCreate").body({id: 1});
				query.failed = () => { throw new Error("Unknown message"); };

				let ended = false;
				query.fetch().catch(() => { ended = true; });

				requests[0].cut();
				await wait(0);

				return {ended: ended};
			'),
			'une coupure dont l\'affichage échoue parvient à l\'appelant'
		);

	}

	/** Un champ peut recalculer son formulaire à la saisie : la validation qui suit ne doit pas s'y perdre. */
	public function testFormSentDuringItsCalculation(): void {

		$this->assertEquals(
			['form' => 'sent', 'again' => 'LOCK_FAILED', 'requests' => ['/client/client:doCalculate', 'https://www.dev/client/client:doCreate']],
			$this->play('
				const validate = () => press("form[data-ajax-form]", form, createButton({}));

				attempt(() => new Ajax.Query(form).url("/client/client:doCalculate").body({id: 1}).fetch());

				return {form: validate(), again: validate(), requests: requests.map(({url}) => url)};
			'),
			'le formulaire part pendant son recalcul, et une seule fois'
		);

	}

	/**
	 * Une création peut durer plus de dix secondes, et `data-waiter` la montre en cours jusqu'à la réponse. Cette attente
	 * n'arrête que la souris, pas la touche Entrée dans un champ : un bouton rendu avant la réponse créerait deux fois.
	 */
	public function testSecondSendingDuringALongCreation(): void {

		// Sans valeur, l'attribut laisse son libellé au bouton
		foreach(['Création en cours' => 'Création en cours', '' => 'Créer'] as $waiter => $label) {

			$this->assertEquals(
				['during' => [$label, FALSE, FALSE, 1], 'after' => ['Créer', 'sent']],
				$this->play('
					const button = createButton({waiter: '.json_encode($waiter).'});
					form.submits = [button];

					button.click();
					await wait(12000);
					const during = [button.innerHTML, button.click(), button.enter(), requests.length];

					await wait(9000);
					requests[0].answer({__instructions: []});
					await wait(0);

					return {during: during, after: [button.innerHTML, button.enter()]};
				'),
				'`data-waiter="'.$waiter.'"` : à 12 s, ni un clic ni la touche Entrée n\'envoient une seconde création, et la réponse, à 21 s, rend le bouton'
			);

		}

	}

	/** La réponse rend son libellé au bouton avant que la page de ce qui est créé ne soit là. */
	public function testLongCreationWaitsForItsPage(): void {

		foreach([9000, 21000] as $answer) {

			$this->assertEquals(
				['before' => ['Créer', FALSE, 1], 'after' => 'sent'],
				$this->play('
					const button = createButton({waiter: "Création en cours"});
					form.submits = [button];

					button.click();
					await wait('.$answer.');
					requests[0].answer(redirects.http);
					await wait(9999);
					const before = [button.innerHTML, button.enter(), requests.length];

					await wait(1);

					return {before: before, after: button.enter()};
				'),
				'une réponse venue à '.($answer / 1000).' s garde le bouton jusqu\'à la page, qui a 10 s pour venir'
			);

		}

	}

	/** Un lien de PDF se rend de lui-même au bout de 8 s : une réponse perdue en route ne doit pas l'empêcher de repartir. */
	public function testLinkWithItsOwnDelayComesBackAfterTenSeconds(): void {

		$this->assertEquals(
			['before' => 'LOCK_FAILED', 'after' => 'sent'],
			$this->play('
				const link = createNode();
				link.dataset = {waiter: "Création en cours", waiterTimeout: "8"};

				send(link);
				await wait(9999);
				const before = send(link);

				await wait(1);

				return {before: before, after: send(link)};
			'),
			'le verrou d\'un lien qui se donne un délai se rend à 10 s, comme les autres'
		);

	}

}
?>
