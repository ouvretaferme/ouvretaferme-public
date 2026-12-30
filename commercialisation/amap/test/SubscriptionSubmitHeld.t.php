<?php
namespace amap;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * « Je m'engage » cliqué aussitôt après une quantité, pendant que le serveur refait le montant : le clic se perdait sans
 * rien dire, le bouton étant désactivé le temps de la réponse. Il attend le montant, puis part.
 *
 * Ce qui s'y prouve :
 *
 * 1. la souscription, dont la marche de la quantité porte aussi le bouton ;
 * 2. « Changer de produit », dont le formulaire entier range les refus ;
 * 3. un seul envoi, après la dernière réponse et non avant, le bouton grisé jusque-là ;
 * 4. deux formulaires qui redemandent chacun le leur : aucun ne reste retenu une fois les réponses arrivées ;
 * 5. une coupure pendant l'attente : rien ne part, le bouton se rend, et l'écran le dit.
 *
 * Sans base, et sur un formulaire réduit à ce que lisent les gestes.
 *
 * Lancement : dev/test package=amap file=SubscriptionSubmitHeld
 */
class SubscriptionSubmitHeldTest extends \Test {

	use \util\ScreenNodeFixture;

	public function testTheSubscriptionKeepsTheClick(): void {
		$this->assertEquals([FALSE, TRUE, 0, 0, 1, FALSE], $this->play('subscription-form', 'price'), 'le clic fait pendant le calcul du montant est perdu, ou part avant lui');
	}

	public function testTheChangeOfProductKeepsTheClick(): void {
		$this->assertEquals([FALSE, TRUE, 0, 0, 1, FALSE], $this->play('subscription-product', 'number'), 'le clic fait pendant le calcul du changement de produit est perdu, ou part avant lui');
	}

	// Une seule demande attend son tour : celle du second formulaire, remplacée par le premier, ne part jamais
	public function testAReplacedRequestReleasesItsForm(): void {

		$form = new \util\FormUi();

		$h = '';

		foreach(['subscription-form', 'subscription-product'] as $id) {
			$h .= $form->openAjax('/amap/subscription:doSubscribe', ['id' => $id, 'data-planned' => '/amap/subscription:planned']);
				$h .= $form->submit(s("Je m'engage"));
			$h .= $form->close();
		}

		$this->assertEquals([[TRUE, TRUE], [TRUE, FALSE], [FALSE, FALSE], ['subscription-form']], $this->playScreen(
			['commercialisation/amap/static/js/subscription.js'],
			['forms' => $h],
			['empty' => []],
			'
				open(screens.forms);

				const forms = [get("#subscription-form"), get("#subscription-product")];
				const sent = [];
				const ask = form => run(form, "AmapSubscription.queryPlanned(this, this)");
				const areGrey = () => forms.map(form => form.querySelector("[type=\"submit\"]").classList.contains("disabled"));

				forms.forEach(form => form.requestSubmit = () => sent.push(form.id));

				forms.forEach(ask);
				forms.forEach(form => {
					const event = new CustomEvent("submit", {bubbles: true});
					Object.assign(event, {submitter: form.querySelector("[type=\"submit\"]"), preventDefault: () => {}, stopImmediatePropagation: () => {}});
					form.dispatchEvent(event);
				});

				const waiting = areGrey();
				ask(forms[0]);
				const replaced = areGrey();
				await answer(0, answers.empty);
				await answer(1, answers.empty);

				return [waiting, replaced, areGrey(), sent];
			'
		), 'un formulaire reste retenu après la dernière réponse');

	}

	public function testACutIsSaid(): void {

		$form = new \util\FormUi();

		$h = $form->openAjax('/amap/subscription:doSubscribe', ['id' => 'subscription-form', 'data-planned' => '/amap/subscription:planned']);
			$h .= $form->submit(s("Je m'engage"));
		$h .= $form->close();

		$this->assertEquals([TRUE, FALSE, 0, ['La panne.']], $this->playScreen(
			['commercialisation/amap/static/js/subscription.js'],
			['form' => $h],
			[],
			'
				const shown = [];
				context.Lime.Alert.showStaticError = message => shown.push(message);
				document.body.dataset.ajaxFailure = "La panne.";

				open(screens.form);

				const form = get("form");
				const submitter = get("[type=\"submit\"]");

				let sent = 0;
				form.requestSubmit = () => sent++;

				run(form, "AmapSubscription.queryPlanned(this, this)");

				const event = new CustomEvent("submit", {bubbles: true});
				Object.assign(event, {submitter, preventDefault: () => {}, stopImmediatePropagation: () => {}});
				form.dispatchEvent(event);

				const waiting = submitter.classList.contains("disabled");
				await cut(0);

				return [waiting, submitter.classList.contains("disabled"), sent, shown];
			'
		), 'la coupure ne se dit pas, ou l\'envoi retenu part quand même');

	}

	/**
	 * Le bouton désactivé ou non et grisé pendant l'attente, puis les envois après le clic, la première et la dernière
	 * réponse, et le bouton grisé à la fin. `$field` est le champ dont le changement redemande aussitôt le montant.
	 */
	private function play(string $id, string $field): ?array {

		$form = new \util\FormUi();

		$h = $form->openAjax('/amap/subscription:doSubscribe', ['id' => $id, 'data-planned' => '/amap/subscription:planned']);
			$h .= '<section class="onboarding-step is-current">';
				$h .= $form->number('number', 1);
				$h .= $form->number('price', 1);
				$h .= $form->submit(s("Je m'engage"));
			$h .= '</section>';
		$h .= $form->close();

		return $this->playScreen(
			['commercialisation/amap/static/js/subscription.js'],
			['form' => $h],
			['empty' => []],
			'
				open(screens.form);

				const form = get("form");
				const submitter = get("[type=\"submit\"]");

				let sent = 0;
				form.requestSubmit = () => sent++;

				["2", "3"].forEach(value => {
					type(get("[name=\"'.$field.'\"]"), value);
					leave(get("[name=\"'.$field.'\"]"));
				});

				const disabled = submitter.disabled;

				const event = new CustomEvent("submit", {bubbles: true, cancelable: true});
				Object.assign(event, {submitter, preventDefault: () => {}, stopImmediatePropagation: () => {}});
				form.dispatchEvent(event);

				const isGrey = () => submitter.classList.contains("disabled");
				const waiting = isGrey();
				const clicked = sent;
				await answer(0, answers.empty);
				const first = sent;
				await answer(1, answers.empty);

				return [disabled, waiting, clicked, first, sent, isGrey()];
			'
		);

	}

}
?>
