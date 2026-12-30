<?php
namespace payment;

/**
 * Les écrans du remboursement en ligne, que seul un prestataire propose : le pendant de OnlineRefundLib.
 *
 * Le prestataire se déclare en répondant à l'événement `getOnlineRefundUi` par un observateur `ui/Payment.o.php` de
 * son package, qui rend sa classe, fille de OnlineRefundProviderUi. Une installation en déclare au plus un. Sans
 * déclaration, rien ne s'affiche : ni bouton, ni badge, ni carte.
 *
 * Tests : `payment/test/Partner.t.php`, `payment/test/PartnerEmpty.t.php`.
 */
class OnlineRefundUi {

	use \Notifiable;

	private static ?array $onlineRefund = NULL;

	/**
	 * @return class-string<OnlineRefundProviderUi>|NULL
	 */
	public static function getProvider(): ?string {

		return array_first(self::$onlineRefund ??= self::notifyProvider('getOnlineRefundUi', OnlineRefundProviderUi::class));

	}

	public static function getButton(\selling\Sale $eSale, Payment $ePayment): string {

		$provider = self::getProvider();

		return ($provider === NULL or $ePayment->empty()) ? '' : $provider::getButton($eSale, $ePayment);

	}

	public static function getReconnect(Payment $ePayment): string {

		$provider = self::getProvider();

		return ($provider === NULL or $ePayment->empty()) ? '' : $provider::getReconnect($ePayment);

	}

	public static function getMenuItem(\selling\Sale $eSale): string {

		$provider = self::getProvider();

		return ($provider === NULL) ? '' : $provider::getMenuItem($eSale);

	}

	public static function getBadge(\selling\Sale|\selling\Invoice $e, bool $alert = TRUE): string {

		$provider = self::getProvider();

		return ($provider === NULL) ? '' : $provider::getBadge($e, $alert);

	}

	public static function getLostToNoteText(float $amount, bool $disputeLost): string {

		$provider = self::getProvider();

		return ($provider === NULL) ? '' : $provider::getLostToNoteText($amount, $disputeLost);

	}

	public static function getCardsBySale(\selling\Sale $eSale): string {

		$provider = self::getProvider();

		return ($provider === NULL) ? '' : $provider::getCardsBySale($eSale);

	}

	public static function getCardsByInvoice(\selling\Invoice $eInvoice): string {

		$provider = self::getProvider();

		return ($provider === NULL) ? '' : $provider::getCardsByInvoice($eInvoice);

	}

	public static function getCreditNoteCards(\selling\Sale|\selling\Invoice $eElement): string {

		$provider = self::getProvider();

		return ($provider === NULL) ? '' : $provider::getCreditNoteCards($eElement);

	}

	public static function getCreditNoteInformation(Payment $ePayment): string {

		$provider = self::getProvider();

		return ($provider === NULL or $ePayment->empty()) ? '' : $provider::getCreditNoteInformation($ePayment);

	}

}
?>
