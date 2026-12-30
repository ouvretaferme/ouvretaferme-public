<?php
namespace trial;

/**
 * Le logo d'un financeur (`Funder.logo`), déposé sur un financeur déjà enregistré.
 */
class FunderLogoLib extends \media\MediaLib {

	protected $type = 'trial-funder-logo';

	/**
	 * Le financeur dont qui a créé l'essai dépose le logo, posté avec l'image (`/media/`). La route des médias n'a pas
	 * d'autre garde que celle-ci : le droit est celui d'écrire les financeurs de l'essai (`Funder::canWrite()`).
	 */
	public function buildElement(): Funder {

		$eFunder = POST('id', 'trial\Funder');

		if(
			$eFunder->empty() or
			Funder::model()
				->select(Funder::getSelection())
				->get($eFunder) === FALSE
		) {
			throw new \NotExistsAction('Funder');
		}

		if($eFunder->canWrite() === FALSE or $eFunder->acceptUpdate() === FALSE) {
			throw new \NotAllowedAction();
		}

		return $eFunder;

	}

}
?>
