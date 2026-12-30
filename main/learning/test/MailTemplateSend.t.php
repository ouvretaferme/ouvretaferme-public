<?php
namespace learning;

/**
 * L'objet d'un e-mail est du texte, que l'aperçu encode (`\mail\CustomizeUi::getMailExample()`) : un
 * nom de formation ou un objet personnalisé qui porte du HTML ne s'exécute pas dans le panneau de
 * l'équipe.
 *
 * Lancement : dev/test package=learning file=MailTemplateSend
 */
class MailTemplateSendTest extends \Test {

	public function testSubjectEncoded(): void {

		$mail = ['Le lien de la visio « <b>zzFormation</b> »', '', '<p>zzContenu</p>'];

		if($this->assertDecorPresent(MailTemplateUi::hasPreview($mail), 'le package mail, qui rend l\'aperçu') === FALSE) {
			return;
		}

		$h = MailTemplateUi::getSend('', '', $mail);

		$this->assertFalse(str_contains($h, '<b>zzFormation</b>'), 'l\'objet ne passe jamais brut');
		$this->assertTrue(str_contains($h, encode('<b>zzFormation</b>')), 'l\'objet se lit encodé dans l\'aperçu');

	}

}
?>
