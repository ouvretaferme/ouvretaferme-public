<?php
namespace trial;

class FunderLogoUi extends \media\MediaUi {

	protected $type = 'trial-funder-logo';

	// Un logo se garde entier, quelle que soit sa forme : pas de panneau de recadrage à l'envoi.
	protected bool $crop = FALSE;

	protected function getCameraContent(\Element $eElement, int|string|null $size = NULL, int|string|null $width = NULL, int|string|null $height = NULL): string {
		return FunderUi::getLogo($eElement);
	}

}
?>
