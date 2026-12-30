<?php
namespace trial;

class FunderUi {

	public function __construct() {

		\Asset::css('trial', 'trial.css');
		\Asset::js('trial', 'trial.js');

	}

	/**
	 * Le logo d'un financeur entier, quelle que soit sa forme (`media-rectangle-view` le pose en `contain`). Rien
	 * sans logo : la carte et l'appareil photo portent alors le seul nom ou le cadre vide.
	 */
	public static function getLogo(Funder $eFunder): string {

		$eFunder->expects(['name', 'logo']);

		if($eFunder['logo'] === NULL) {
			return '';
		}

		$ui = new FunderLogoUi();

		return '<div class="media-rectangle-view" style="background-image: url('.$ui->getUrlByElement($eFunder, 'm').');"></div>';

	}

	/**
	 * Les financeurs en cartes égales, le nom en gras sous le logo, ou seul à sa place sans logo (décidé le 2026-12-16).
	 */
	public function getCards(\Collection $cFunder): string {

		$h = '<div class="util-cards util-cards-small">';

			foreach($cFunder as $eFunder) {

				$h .= '<div class="util-card trial-funder-card">';

					if($eFunder['logo'] !== NULL) {
						$h .= '<div class="trial-funder-logo">'.self::getLogo($eFunder).'</div>';
						$h .= '<div class="trial-funder-name">'.encode($eFunder['name']).'</div>';
					} else {
						$h .= '<div class="trial-funder-logo trial-funder-name">'.encode($eFunder['name']).'</div>';
					}

				$h .= '</div>';

			}

		$h .= '</div>';

		return $h;

	}

	/**
	 * Les financeurs dans le formulaire de l'essai, rangés à la poignée comme les choix d'un critère. Un financeur
	 * s'ajoute tout de suite (`TrialFunderForm.add()`, vers `/trial/funder:doCreate`), pour que son logo se
	 * dépose aussitôt ; son nom, sa place et son retrait s'écrivent avec l'essai (`FunderLib::buildForTrial()`).
	 * Chaque rang porte l'id du financeur, que le serveur relit, et l'ordre des rangs est celui du formulaire.
	 */
	public function getField(\util\FormUi $form, Trial $eTrial, \Collection $cFunder): string {

		// `data-full` cache la ligne d'ajout au plafond, `TrialFunderForm.refresh()` le tient à jour.
		$h = '<div class="trial-funders" data-trial="'.$eTrial['id'].'" data-max="'.TrialSetting::FUNDERS_MAX.'" data-full="'.(int)($cFunder->count() >= TrialSetting::FUNDERS_MAX).'" onrender="TrialFunderForm.start(this)">';

			$h .= '<div class="util-table util-table-bordered util-table-middle trial-table-funders" '.\main\FormRowsUi::getAttributes().'>';

				$h .= '<div class="util-table-head">';
					$h .= '<div></div>';
					$h .= '<div>'.s("Logo").'</div>';
					$h .= '<div>'.s("Nom").'</div>';
					$h .= '<div></div>';
				$h .= '</div>';

				foreach($cFunder as $eFunder) {
					$h .= $this->getRow($form, $eFunder);
				}

			$h .= '</div>';

			$h .= '<div class="trial-funders-add" data-wrapper="funder-name">';
				$h .= $form->inputGroup(
					$form->text('funders[new]', NULL, ['id' => 'trial-funder-new', 'placeholder' => s("Nom du financeur"), 'maxlength' => Funder::model()->getPropertyRange('name')[1]]).
					'<a onclick="TrialFunderForm.add(this)" class="btn btn-outline-primary">'.\Asset::icon('plus-circle').' '.s("Ajouter").'</a>'
				);
				$h .= \util\FormUi::info(s("Ajoutez le financeur pour pouvoir déposer son logo, dans la limite de {value} financeurs.", TrialSetting::FUNDERS_MAX));
			$h .= '</div>';

			$h .= \main\DesignUi::getCallout('info', s("L'essai a atteint la limite de {value} financeurs.", TrialSetting::FUNDERS_MAX), 'trial-funders-full');

		$h .= '</div>';

		return $h;

	}

	public function getRow(\util\FormUi $form, Funder $eFunder): string {

		$index = $eFunder['id'];

		$h = '<div class="util-table-row" data-form-row data-funder="'.$eFunder['id'].'">';

			$h .= '<div>'.\main\DesignUi::getDragHandle().'</div>';

			$h .= '<div>'.new FunderLogoUi()->getCamera($eFunder, width: 'var(--trial-funder-logo-width)', height: '3.5rem').'</div>';

			$h .= '<div data-wrapper="name['.$index.']">';
				$h .= $form->hidden('funders[id]['.$index.']', $eFunder, ['id' => 'trial-funder-'.$index.'-id']);
				$h .= $form->text('funders[name]['.$index.']', $eFunder['name'], ['id' => 'trial-funder-'.$index.'-name', 'maxlength' => Funder::model()->getPropertyRange('name')[1]]);
			$h .= '</div>';

			$h .= '<div>';
				$h .= '<a onclick="TrialFunderForm.remove(this)" class="btn btn-only-icon btn-sm btn-outline-danger">'.\Asset::icon('x-lg').'<span class="util-icon-name">'.s("Retirer le financeur").'</span></a>';
			$h .= '</div>';

		$h .= '</div>';

		return $h;

	}

	public static function p(string $property): \PropertyDescriber {

		$d = Funder::model()->describer($property, [
			'name' => s("Nom du financeur"),
			'logo' => s("Logo"),
		]);

		return $d;

	}

}
?>
