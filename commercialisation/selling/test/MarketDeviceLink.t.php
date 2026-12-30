<?php
namespace selling;

require_once LIME_DIRECTORY.'/framework/util/test/AjaxNodeFixture.php';

/**
 * De deux liens que la caisse de l'appareil demande au serveur, touchés coup sur coup, seule la page du dernier s'affiche :
 * elle arrête le clic avant l'écouteur du cadriciel et suit ces liens elle-même (`SellingMarketDevice.clickServer()`).
 *
 * Les scripts de la caisse et du cadriciel se jouent sous node, le serveur est simulé. Sans base.
 *
 * Lancement : dev/test package=selling file=MarketDeviceLink
 */
class MarketDeviceLinkTest extends \Test {

	use \util\AjaxNodeFixture;

	const SCRIPTS = [
		LIME_DIRECTORY.'/commercialisation/selling/static/js/marketDeviceQueue.js',
		LIME_DIRECTORY.'/commercialisation/selling/static/js/marketDeviceSend.js',
		LIME_DIRECTORY.'/commercialisation/selling/static/js/marketDevice.js',
	];

	/**
	 * Joue `$scenario` sur la caisse connectée au réseau. `touch()` touche un lien, `painted` garde les adresses dont la
	 * caisse demande de peindre l'absence (`openOffline()`).
	 */
	private function touch(string $scenario): array {

		return $this->play('
			const page = Object.assign(load(), {AbortSignal: AbortSignal});

			vm.runInContext('.json_encode(self::SCRIPTS).'.map(read).join("\n") + "globalThis.Device = SellingMarketDevice; globalThis.Send = SellingMarketDeviceSend;", page);

			const {Device, Send} = page;
			Send.network = "online";
			Send.readTimeout({dataset: {sendTimeout: "10"}});

			const painted = [];
			Device.openOffline = url => painted.push(url) > 0;
			Device.getContext = () => null;

			const touch = (node = createNode()) => {

				node.matches = () => false;
				node.closest = selector => selector.startsWith("a[href]") ? node : null;

				return attempt(() => {
					Device.clickServer({target: node, ctrlKey: false, metaKey: false, preventDefault: () => {}, stopImmediatePropagation: () => {}});
					return Promise.resolve();
				});

			};

			'.$scenario.'
		');

	}

	public function testLastLinkTouchedIsShown(): void {

		$this->assertEquals(
			['early' => NULL, 'last' => 12],
			$this->touch('
				touch();
				touch();

				requests[0].answer(show(1));
				await wait(0);
				const early = total.value;

				requests[1].answer(show(12));
				await wait(0);

				return {early: early, last: total.value};
			'),
			'la page du premier lien ne s\'affiche pas avant celle du second'
		);

		$this->assertEquals(
			['last' => 12, 'late' => 12],
			$this->touch('
				touch();
				touch();

				requests[1].answer(show(12));
				await wait(0);
				const last = total.value;

				requests[0].answer(show(1));
				await wait(0);

				return {last: last, late: total.value};
			'),
			'et ne la remplace pas quand elle vient après elle'
		);

	}

	/** Une page de la caisse restée sans réponse se peint absente : celle d'un lien dépassé couvrirait la page du dernier. */
	public function testOvertakenLinkWithoutAnswerLeavesThePage(): void {

		$this->assertEquals(
			['total' => 12, 'painted' => []],
			$this->touch('
				touch();
				touch();

				requests[1].answer(show(12));
				await wait(0);
				requests[0].cut();
				await wait(0);

				return {total: total.value, painted: painted};
			'),
			'le premier lien resté sans réponse ne peint rien'
		);

		$this->assertEquals(
			['total' => 1, 'painted' => ['https://www.dev/clients']],
			$this->touch('
				touch();
				requests[0].answer(show(1));
				await wait(0);

				touch();
				requests[1].cut();
				await wait(0);

				return {total: total.value, painted: painted};
			'),
			'le dernier lien resté sans réponse peint l\'absence de sa page'
		);

	}

	public function testLinkTouchedTwiceIsAskedOnce(): void {

		$this->assertEquals(
			['touches' => ['sent', 'LOCK_FAILED'], 'sent' => 1, 'waiting' => [TRUE, FALSE], 'total' => 1],
			$this->touch('
				const link = Object.assign(createNode(), {dataset: {waiter: ""}});
				const touches = [touch(link), touch(link)];
				const waiting = [link.classList.contains("click-waiting")];

				requests[0].answer(show(1));
				await wait(0);

				waiting.push(link.classList.contains("click-waiting"));

				return {touches: touches, sent: requests.length, waiting: waiting, total: total.value};
			'),
			'un lien touché deux fois part une fois, et ne reste pas en attente une fois sa page affichée'
		);

	}

}
?>
