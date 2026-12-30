<?php
namespace payment;

require_once __DIR__.'/../../../framework/util/test/ScreenNodeFixture.php';

/**
 * Le panneau des règlements compare le total saisi au montant dû au centime : 10,10 € et 20,20 € soldent 30,30 €, alors
 * que leur somme en JavaScript vaut 30,299999999999997.
 *
 * L'écran est réduit à ce que `Payment.recalculate()` en lit, aux noms que pose `PaymentTransactionUi::update()`.
 *
 * Lancement : dev/test package=payment file=PaymentTotalScreen
 */
class PaymentTotalScreenTest extends \Test {

	use \util\ScreenNodeFixture;

	/** Le total retenu, s'il est affiché en erreur, et si l'enregistrement le tient pour équilibré. */
	private function recalculate(string $target, array $amounts): array {

		$h = '<div id="payment-update-list" data-balanced="0">';

			foreach($amounts as $position => $amount) {
				$h .= '<div class="payment-update"><input type="number" name="amountIncludingVat['.$position.']" value="'.$amount.'"/></div>';
			}

		$h .= '</div>';
		$h .= '<div id="payment-update-total" data-target="'.$target.'" data-value="0"><span id="payment-update-amount"></span></div>';

		return $this->playScreen(['commercialisation/payment/static/js/payment.js'], ['update' => $h], [], '
			open(screens.update);
			type(get("input"), get("input").value);
			return [get("#payment-update-total").dataset.value, get("#payment-update-total").classList.contains("payment-update-total-error"), get("#payment-update-list").dataset.balanced];
		');

	}

	public function testTotalIsComparedToTheCent(): void {

		$this->assertEquals(['30.3', FALSE, '1'], $this->recalculate('30.3', ['10.10', '20.20']), 'deux règlements qui soldent');
		$this->assertEquals(['0', FALSE, '1'], $this->recalculate('0', ['0.30', '-0.10', '-0.20']), 'trois règlements qui se compensent');
		$this->assertEquals(['30.29', TRUE, '0'], $this->recalculate('30.3', ['10.10', '20.19']), 'un centime manquant reste signalé');
		$this->assertEquals(['10.1', TRUE, '0'], $this->recalculate('30.3', ['10.10', '']), 'un montant vide ne compte pas');

	}

}
?>
