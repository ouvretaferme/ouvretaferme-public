<?php
/**
 * Le matin, les parts de livraisons faites restées dues que le solde de la cagnotte couvre
 * (`\pass\PaymentLib::resumeWallet()`), puis l'e-mail de cagnotte basse (`\pass\PaymentLib::emailWalletLow()`), qui lit
 * les parts et le solde qu'elles laissent.
 */
new Page()
	->cron('low', function($data) {

		\pass\PaymentLib::resumeWallet();
		\pass\PaymentLib::emailWalletLow();

	}, interval: '0 8 * * *');
?>
