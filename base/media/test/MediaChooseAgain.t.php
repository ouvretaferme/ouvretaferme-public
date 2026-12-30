<?php
namespace media;

require_once __DIR__.'/MediaChooseFixture.php';

/**
 * Le même fichier choisi de nouveau relance l'envoi : recadrage abandonné, champ rendu par `MediaUi` ou photo déposée
 * sur une galerie. Le champ se vide au clic qui rouvre le choix, et pas plus tôt, `Lime.Panel.hasInput()` tenant un
 * champ rempli pour une saisie en cours. Les photos d'un message de la communauté se jugent chez elle.
 *
 * upload.js, media.js et les scripts des types tournent dans node (`MediaChooseFixture`).
 *
 * Lancement : dev/test package=media file=MediaChooseAgain
 */
class MediaChooseAgainTest extends \Test {

	use MediaChooseFixture;

	public function testAnAbandonedCropOpensAgain(): void {

		$result = $this->play('
			const field = makeField("product-vignette", "1");
			await choose(field, ["photo.jpg"]);
			await choose(field, ["photo.jpg"]);
		');

		$this->assertEquals(2, $result['crops'], 'la même photo rouvre le panneau de recadrage');

	}

	/**
	 * Les champs que `MediaUi` rend portent ce que le sélecteur de media.js cherche. Ceux que la communauté écrit
	 * elle-même se jugent chez elle (`forum\ComposeScriptTest`).
	 */
	public function testTheRenderedFieldIsEmptiedAtClick(): void {

		$ui = new MaintenanceDoneUi();

		$fields = [];

		foreach([$ui->getUploadLink(), $ui->getCaptureLink()] as $html) {

			preg_match('/<input ([^>]*)>/', $html, $input);
			preg_match_all('/([a-z-]+)="([^"]*)"/', $input[1], $attributes, PREG_SET_ORDER);

			$fields[] = array_column($attributes, 2, 1);

		}

		$result = $this->play('
			for(const attributes of '.json_encode($fields).') {
				const field = fileField(attributes);
				field.files = [file("photo.jpg")];
				click(field);
				left.push(field.files.length);
			}
		');

		$this->assertEquals([0, 0], $result['left'], 'le clic vide le champ du choix sur le disque comme celui de l\'appareil');

	}

	// Le dépôt d'un essai variétal remplit le champ par script et émet « change », sans clic.
	public function testADropOnATrialGalleryStillSends(): void {

		$result = $this->play('
			const field = makeField("trial-photo");
			await dropOnGallery(field, "photo.jpg");
			input = hasInput(field);
		');

		$this->assertEquals(['photo.jpg'], $result['sent'], 'la photo déposée sur la galerie part');
		$this->assertEquals(TRUE, $result['input'], 'et le champ la garde');

	}

}
?>
