<?php
namespace amap;

class WalletRefund extends WalletRefundElement {

	/** Une somme rendue se lit où se lit la ligne de cagnotte qui la porte, chez le producteur. */
	public function canRead(): bool {

		$this->expects(['wallet']);
		return $this['wallet']->canRead();

	}

}
?>
