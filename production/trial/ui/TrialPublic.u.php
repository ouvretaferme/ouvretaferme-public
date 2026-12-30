<?php
namespace trial;

/**
 * Les essais publiés d'un groupe, lus sans compte sur son adresse publique (`reseau.<domaine>/{fqn}`) : leur liste
 * sur la page du groupe, puis la page de chacun, sa Présentation et ses résultats (`SynthesisUi`, `$public`).
 */
class TrialPublicUi {

	public function __construct() {

		\Asset::css('trial', 'trial.css');
		\Asset::js('trial', 'trial.js');

	}

	public static function url(\structure\Community $eCommunity, Trial $eTrial): string {
		return \structure\CommunityUi::url($eCommunity).'/essais/'.$eTrial['id'];
	}

	public function getList(\structure\Community $eCommunity, \Collection $cTrial): string {

		$ui = new TrialUi();

		$h = '<div class="util-stack">';

			$h .= \main\DesignUi::getTitle('h2', s("Essais variétaux").' '.\main\DesignUi::getCounter($cTrial->count()));

			$h .= '<div class="util-cards util-cards-1">';

				foreach($cTrial as $eTrial) {
					$h .= $ui->getDeck($eTrial, self::url($eCommunity, $eTrial));
				}

			$h .= '</div>';

		$h .= '</div>';

		return $h;

	}

	/**
	 * La tête de la page d'un essai, sous le bandeau du groupe qui porte le titre de la page. Un essai rouvert reste
	 * public (décidé le 2026-12-16) : il dit alors depuis quand il l'est, et non une clôture qui n'a plus cours.
	 */
	public function getHeader(Trial $eTrial): string {

		$state = $eTrial->isClosed() ?
			'<span class="badge badge-success badge-dot">'.s("Clôturé le {value}", \util\DateUi::numeric($eTrial['closedAt'], \util\DateUi::DATE)).'</span>' :
			'<span class="badge badge-info badge-dot">'.s("Publié le {value}", \util\DateUi::numeric($eTrial['publishedAt'], \util\DateUi::DATE)).'</span>';

		return \main\DesignUi::getPageHeader(encode($eTrial['name']), state: $state, level: 2);

	}

}
?>
