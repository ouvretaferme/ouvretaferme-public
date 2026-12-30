<?php
namespace amap;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * Le panneau de la résiliation dit ce que laisse la dernière distribution choisie. Il est celui du dernier choix, quel que
 * soit l'ordre des réponses, et garde le motif tapé et le refus de prévenir l'adhérent, que le serveur ne connait pas.
 * « Résilier » ne se clique pas tant que les chiffres de la date choisie ne sont pas là, comme le bouton de l'arrêt que
 * demande l'adhérent.
 *
 * Sans base : la souscription et ses chiffres sont construits à la main, le panneau et les réponses passent par l'interface.
 *
 * Lancement : dev/test package=amap file=SubscriptionCancelLatest
 */
class SubscriptionCancelLatestTest extends \Test {

	use \util\ScreenNodeFixture;

	public function testPanelIsTheOneOfTheLastDate(): void {

		$this->assertEquals([['2027-03-04', '2027-03-11'], '2 sur 3', 'Déménagement', TRUE], $this->play('
			await answer(1, answers.two);
			await answer(0, answers.one);
		'), 'le panneau d\'une première date, arrivé après, ne remplace pas celui de la seconde, et la saisie reste');

	}

	public function testPanelIsTheOneOfTheLastDateWhenAnswersCameInOrder(): void {

		$this->assertEquals([['2027-03-04', '2027-03-11'], '2 sur 3', 'Déménagement', TRUE], $this->play('
			await answer(0, answers.one);
			await answer(1, answers.two);
		'), 'le panneau d\'une première date, arrivé d\'abord, n\'empêche pas celui de la seconde de s\'afficher, et la saisie reste');

	}

	public function testTheButtonWaitsForTheFiguresOfTheDate(): void {

		$this->assertEquals([TRUE, TRUE, FALSE], $this->play('
			const waiting = [isClosed()];
			await answer(0, answers.one);
			waiting.push(isClosed());
			await answer(1, answers.two);
			waiting.push(isClosed());
		', 'waiting'), '« Résilier » se clique sans les chiffres de la date choisie, ou ne se clique plus une fois qu\'ils sont là');

	}

	/** Une date que ses ventes refusent masque le choix de prévenir l'adhérent, et ne le perd pas. */
	public function testTheAnswersSurviveADateThatIsRefused(): void {

		$this->assertEquals([[TRUE, TRUE], ['2027-03-04', '2027-03-11', '2027-03-18'], '2 sur 3', 'Déménagement', TRUE], $this->play('
			await answer(1, answers.refused);
			const refused = [document.querySelector(`.hide [name="notify"]`) !== null, document.querySelector(`#panel-subscription-cancel [type="submit"]`) === null];
			choose(get(`[name="endAt"]`), "2027-03-18");
			await answer(2, answers.two);
		', '[
			refused,
			requests.map(({url}) => new URL(url, "https://www.dev").searchParams.get("endAt")),
			get("#panel-subscription-cancel dd").textContent,
			get(`[name="canceledReason"]`).value,
			get(`[name="notify"][value="0"]`).checked,
		]'), 'une date refusée propose de résilier ou de prévenir, ou efface ce qui était répondu');

	}

	/** La date reste choisie sans ses chiffres, et rien ne dirait pourquoi le bouton ne répond plus. */
	public function testTheButtonComesBackWhenTheReadIsCut(): void {

		$this->assertEquals([TRUE, FALSE], $this->play('
			const waiting = [isClosed()];
			await cut(1);
			waiting.push(isClosed());
		', 'waiting'), '« Résilier » reste fermé après une lecture coupée');

	}

	public function testTheButtonOfTheStopWaitsToo(): void {

		$eSubscriptionRequest = new SubscriptionRequest([
			'subscription' => new Subscription(['id' => PHP_INT_MAX, 'contract' => new Contract(['producer' => new Producer(['amap' => new \structure\Structure(['id' => PHP_INT_MAX])])])]),
			'cDistributionOpen' => new \Collection([
				1 => new Distribution(['id' => 1, 'shopDate' => new \shop\Date(['deliveryDate' => '2027-03-04'])]),
				2 => new Distribution(['id' => 2, 'shopDate' => new \shop\Date(['deliveryDate' => '2027-03-11'])])
			]),
			'eDistributionFirst' => new Distribution(['id' => 1])
		]);

		$form = new \util\FormUi();
		$html = '<div class="panel">'.$form->openAjax('/amap/subscriptionRequest:doCreateCancel').$form->dynamicField($eSubscriptionRequest, 'distribution').$form->submit('Envoyer').$form->close().'</div>';

		$this->assertEquals([FALSE, TRUE, FALSE], $this->playScreen(
			['commercialisation/amap/static/js/subscription.js'],
			['stop' => $html],
			[],
			'
				open(screens.stop);
				const waiting = [get(`[type="submit"]`).disabled];
				choose(get(`[name="distribution"]`), "2");
				waiting.push(get(`[type="submit"]`).disabled);
				await cut(0);
				waiting.push(get(`[type="submit"]`).disabled);
				return waiting;
			'
		), 'le bouton de l\'arrêt se clique sans les chiffres de la date choisie, ou reste fermé après une lecture coupée');

	}

	private function play(string $answers, string $result = '[
		requests.map(({url}) => new URL(url, "https://www.dev").searchParams.get("endAt")),
		get("#panel-subscription-cancel dd").textContent,
		get(`[name="canceledReason"]`).value,
		get(`[name="notify"][value="0"]`).checked,
	]'): ?array {

		$getPanel = function(?string $endAt, int $billedLeft, \Collection $cSaleBlocking = new \Collection()): string {

			$panel = new SubscriptionUi()->cancel(new Subscription([
				'id' => PHP_INT_MAX, 'startAt' => '2027-03-04', 'hasDelivered' => TRUE, 'canceledBy' => Subscription::AMAP,
				'customer' => new \selling\Customer(['id' => PHP_INT_MAX, 'type' => \selling\Customer::PRIVATE, 'name' => 'Lou Martin', 'firstName' => NULL, 'lastName' => 'Martin', 'email' => 'lou@example.org']),
				'customerProducer' => new \selling\Customer(),
				'contract' => new Contract(['producer' => new Producer(['producer' => new \structure\Structure(['id' => PHP_INT_MAX, 'name' => 'Essai'])])]),
				'eSubscriptionRequestChange' => new SubscriptionRequest(),
				'canceled' => ($endAt === NULL) ? NULL : [
					'endAt' => $endAt, 'billedLeft' => $billedLeft, 'billed' => 3, 'postponed' => [], 'amountBefore' => 60.0, 'amountAfter' => $billedLeft * 20.0,
					'owed' => NULL, 'cSubscriptionPaymentExceeding' => new \Collection(), 'cSaleBlocking' => $cSaleBlocking,
				],
			]), new \Collection(array_map(
				fn(string $deliveryDate) => new Distribution(['shopDate' => new \shop\Date(['deliveryDate' => $deliveryDate]), 'postponedTo' => new Distribution()]),
				['2027-03-04', '2027-03-11', '2027-03-18']
			)));

			return '<div id="panel-subscription-cancel" class="panel">'.$panel->body.'</div>';

		};

		$getAnswer = fn(string $endAt, int $billedLeft, \Collection $cSaleBlocking = new \Collection()): array => $this->getAnswer(fn(\AjaxTemplate $t) => $t->qs('#panel-subscription-cancel')->outerHtml($getPanel($endAt, $billedLeft, $cSaleBlocking)));

		$cSaleBlocking = new \Collection([new \selling\Sale(['preparationStatus' => \selling\Sale::CONFIRMED, 'closed' => TRUE, 'invoice' => new \selling\Invoice(), 'deliveredAt' => '2027-03-18'])]);

		return $this->playScreen(
			['commercialisation/amap/static/js/subscription.js'],
			['cancel' => $getPanel(NULL, 0)],
			['one' => $getAnswer('2027-03-04', 1), 'two' => $getAnswer('2027-03-11', 2), 'refused' => $getAnswer('2027-03-11', 2, $cSaleBlocking)],
			'
				const isClosed = () => get("#panel-subscription-cancel [type=\"submit\"]").disabled;
				open(screens.cancel);
				type(get(`[name="canceledReason"]`), "Déménagement");
				click(get(`[name="notify"][value="0"]`));
				choose(get(`[name="endAt"]`), "2027-03-04");
				choose(get(`[name="endAt"]`), "2027-03-11");
				'.$answers.'
				return '.$result.';
			'
		);

	}

}
?>
