<?php
namespace quotation;

/**
 * La réponse d'un membre depuis la page de la collecte dans son réseau : les écrans de la page publique
 * (`ResponseUi`), aux adresses du produit. Le réseau et la collecte s'y nomment par leur id.
 */
class AnswerUi extends ResponseUi {

	/**
	 * Une étape de la réponse, pour la ferme qui répond, vide quand le membre n'en a aucune.
	 */
	public static function urlMemberStep(\structure\Structure $eStructureCommunity, Collect $eCollect, \structure\Structure $eStructureProducer, string $step): string {
		return self::urlMember($eStructureCommunity, $eCollect, $eStructureProducer, ['step' => $step]);
	}

	/**
	 * La page une fois les prix envoyés, qui dit ce que l'envoi a fait (`ResponseLib::SENT_*`).
	 */
	public static function urlMemberSent(\structure\Structure $eStructureCommunity, Collect $eCollect, \structure\Structure $eStructureProducer, string $sent): string {
		return self::urlMember($eStructureCommunity, $eCollect, $eStructureProducer, ['sent' => $sent]);
	}

	/**
	 * La page de la collecte, sur la ferme qui répond.
	 */
	public static function urlMember(\structure\Structure $eStructureCommunity, Collect $eCollect, \structure\Structure $eStructureProducer, array $parameters = []): string {

		if($eStructureProducer->notEmpty()) {
			$parameters['structure'] = $eStructureProducer['id'];
		}

		return CollectUi::url($eStructureCommunity, $eCollect).'?'.http_build_query($parameters);

	}

	protected function getStepUrl(string $step): string {
		return self::urlMemberStep($this->eStructureCommunity, $this->eCollect, $this->eStructureProducer, $step);
	}

	protected function urlStructure(\structure\Structure $eStructureProducer): string {
		return self::urlMember($this->eStructureCommunity, $this->eCollect, $eStructureProducer);
	}

	protected function getAction(string $action): string {

		return '/quotation/community:'.match($action) {
			'doPrices' => 'doAnswerCollect',
			'doStructure' => 'doAnswerStructure',
		};

	}

	protected function getCollectHidden(\util\FormUi $form): string {
		return $form->hidden('id', $this->eStructureCommunity).$form->hidden('collect', $this->eCollect);
	}

	/**
	 * La page une fois les prix de la ferme envoyés : ce que l'envoi a fait, au-dessus de la grille qui les corrige, et
	 * la collecte suivante qui attend les siens (`$eCollectNext`).
	 */
	public function getAnswered(int $prices, string $sent, bool $contributor, Collect $eCollectNext): string {

		$button = $eCollectNext->empty() ?
			'' :
			'<a href="'.CollectUi::url($this->eStructureCommunity, $eCollectNext).'" class="btn btn-outline-primary">'.s("Répondre à {value}", encode($eCollectNext['name'])).'</a>';

		return $this->getSentBlock($prices, $sent, $contributor, $button);

	}

	/**
	 * Le membre sans ferme qui a déjà répondu. Le bloc ne porte ni ses prix ni son lien : l'adresse d'un compte peut ne pas
	 * être vérifiée, et seul l'e-mail les rend à qui la reçoit (`CollectResponseLib::fillAnsweredByEmail()`).
	 */
	public function getAnsweredByEmail(): string {

		return \main\DesignUi::getBlockEmpty(
			s("Vous avez déjà répondu à cette collecte"),
			s("Modifiez vos prix depuis le lien reçu par e-mail.")
		);

	}

}
?>
