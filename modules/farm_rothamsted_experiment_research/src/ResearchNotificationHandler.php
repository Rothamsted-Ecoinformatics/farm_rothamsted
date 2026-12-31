<?php

declare(strict_types=1);

namespace Drupal\farm_rothamsted_experiment_research;

use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Entity\RevisionLogInterface;
use Drupal\Core\Field\EntityReferenceFieldItemListInterface;
use Drupal\Core\Mail\MailManagerInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\comment\CommentInterface;
use Drupal\farm_rothamsted_experiment_research\Entity\RothamstedDesignInterface;
use Drupal\farm_rothamsted_experiment_research\Entity\RothamstedExperimentInterface;
use Drupal\farm_rothamsted_experiment_research\Entity\RothamstedProgramInterface;
use Drupal\farm_rothamsted_experiment_research\Entity\RothamstedProposalInterface;
use Drupal\farm_rothamsted_researcher\Entity\RothamstedResearcherInterface;
use Drupal\log\Entity\LogInterface;
use Drupal\plan\Entity\PlanInterface;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Class for managing research notification.
 */
class ResearchNotificationHandler implements ContainerInjectionInterface {

  /**
   * The entity type manager service.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * The mail manager service.
   *
   * @var \Drupal\Core\Mail\MailManagerInterface
   */
  protected $mailManager;

  /**
   * The current user service.
   *
   * @var \Drupal\Core\Session\AccountProxyInterface
   */
  protected $currentUser;

  /**
   * Constructs a new ResearchNotificationHandler object.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   The entity type manager service.
   * @param \Drupal\Core\Mail\MailManagerInterface $mail_manager
   *   The mail manager service.
   * @param \Drupal\Core\Session\AccountProxyInterface $current_user
   *   The current user service.
   */
  public function __construct(EntityTypeManagerInterface $entity_type_manager, MailManagerInterface $mail_manager, AccountProxyInterface $current_user) {
    $this->entityTypeManager = $entity_type_manager;
    $this->mailManager = $mail_manager;
    $this->currentUser = $current_user;
  }

  /**
   * {@inheritDoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('plugin.manager.mail'),
      $container->get('current_user')
    );
  }

  /**
   * Build a new alert for research comments.
   *
   * @param \Drupal\comment\CommentInterface $comment
   *   The comment entity.
   */
  public function buildNewCommentAlert(CommentInterface $comment) {

    // Send comment update to research contacts.
    $emails = [];
    /** @var \Drupal\Core\Entity\FieldableEntityInterface $commented */
    $commented = $comment->getCommentedEntity();
    switch ($comment->bundle()) {
      case 'plan':
        if ($commented->bundle() != 'rothamsted_experiment') {
          return;
        }
        /** @var \Drupal\farm_rothamsted_experiment_research\Entity\RothamstedDesignInterface $design */
        $design = $commented->get('experiment_design')->entity;
        $emails = $this->getDesignResearcherEmails($design);
        break;

      case 'rothamsted_design':
        /** @var \Drupal\farm_rothamsted_experiment_research\Entity\RothamstedDesignInterface $commented */
        $emails = $this->getDesignResearcherEmails($commented);
        break;

      case 'rothamsted_experiment':
        /** @var \Drupal\farm_rothamsted_experiment_research\Entity\RothamstedExperimentInterface $commented */
        $emails = $this->getExperimentResearcherEmails($commented);
        break;

      case 'rothamsted_program':
        /** @var \Drupal\Core\Field\EntityReferenceFieldItemListInterface $researcher_fields */
        $researcher_fields = $commented->get('principal_investigator');
        $emails = $this->getResearcherEmails($researcher_fields, FALSE, 'program');
        break;

      case 'rothamsted_proposal':
        // Merge all the emails into an array, limiting to non-duplicate values.
        // @phpstan-ignore argument.type
        $researchLeads = $this->getResearcherEmails($commented->get('contact'), FALSE, 'proposal');
        // @phpstan-ignore argument.type
        $statisticians = $this->getResearcherEmails($commented->get('statistician'), FALSE, 'proposal');
        // @phpstan-ignore argument.type
        $dataStewards = $this->getResearcherEmails($commented->get('data_steward'), FALSE, 'proposal');
        $emails = array_unique(array_merge($researchLeads, $statisticians, $dataStewards));
        break;

      case 'rothamsted_researcher':
        /** @var \Drupal\farm_rothamsted_researcher\Entity\RothamstedResearcherInterface $researcher */
        $researcher = $commented;
        if ($user_email = $researcher->getNotificationEmail(FALSE, 'researcher')) {
          $emails = [$user_email];
        }
        break;
    }

    // Send comment update to authors of parent comments.
    $parent_count = 0;
    while ($comment->hasParentComment() && $parent_count < 5) {
      $parent_count++;
      $comment = $comment->getParentComment();
      if ($email = $comment->getAuthorEmail()) {
        $emails[] = $email;
      }
    }

    // Get the entity and add a token variable for the entity type.
    $entity_type_id = $comment->getEntityTypeId();
    $params['entity_type_id'] = $entity_type_id;
    $params[$entity_type_id] = $comment;

    // Build email string.
    $emails = array_unique(array_filter($emails));
    $email_string = implode(', ', $emails);

    // Send mail.
    $this->mailManager->mail('farm_rothamsted_notification', 'comment', $email_string, 'en', $params);
  }

  /**
   * Build a new alert for Log entities.
   *
   * @param \Drupal\log\Entity\LogInterface $log
   *   The log entity.
   */
  public function buildNewLogAlert(LogInterface $log) {

    // Build email content.
    $entity_type_id = $log->getEntityTypeId();
    $log_type = $log->get('type')->entity->label();
    $subject = "[site:name]: New $log_type Log";
    $body[] = "[$entity_type_id:revision_user:entity:display-name] has added a new $log_type Log to FarmOS:";
    $body[] = "[$entity_type_id:name]: [$entity_type_id:url:absolute]";
    $body[] = "Please check the details are correct. If you notice anything that needs to be amended, please comment on the log and mark it as 'Needs Review'. Alternatively, if you are named as the owner of this log, you can edit it.";
    $body[] = "If you no longer want to receive log alerts, please click here and opt out of Log Alerts: [configure-notifications]";
    $body[] = "If you have any questions or queries, please contact your FarmOS Data Administrator.";

    // Send mail.
    $params['subject_template'] = $subject;
    $params['body_template'] = $body;
    $emails = $this->getLogExperimentEmails($log);
    $this->sendMail($log, $emails, $params);
  }

  /**
   * Build an updated alert for Log entities.
   *
   * @param \Drupal\log\Entity\LogInterface $log
   *   The log entity.
   */
  public function buildUpdatedLogAlert(LogInterface $log) {

    // Build email content.
    $entity_type_id = $log->getEntityTypeId();
    $log_type = $log->get('type')->entity->label();
    $subject = "[site:name]: Edited $log_type";
    $body[] = "[$entity_type_id:revision_user:entity:display-name] has edited a log you are associated with:";
    $body[] = "[$entity_type_id:name]: [$entity_type_id:url:absolute]";
    array_push($body, ...$this->getEntityFieldDifferences($log));
    $body[] = "Please check the changes are correct. If you notice anything that needs to be amended, please comment on the log and mark it as 'Needs Review'. Alternatively, if you are named as the owner of this log, you can edit it.";
    $body[] = "If you no longer want to receive log alerts, please click here and opt out of Log Alerts: [configure-notifications]";
    $body[] = "If you have any questions or queries, please contact your FarmOS Data Administrator.";

    // Send mail.
    $params['subject_template'] = $subject;
    $params['body_template'] = $body;
    $emails = $this->getLogExperimentEmails($log);
    $this->sendMail($log, $emails, $params);
  }

  /**
   * Builds a new entity alert.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity to create an alert for.
   * @param bool $new_researcher
   *   Boolean if emails should only send to new researchers.
   */
  public function buildNewEntityAlert(EntityInterface $entity, bool $new_researcher = FALSE) {
    $entity_type = $entity->getEntityTypeId();
    $function_name = lcfirst(str_replace('_', '', ucwords("build_new_{$entity_type}_alert", '_')));
    if (!is_callable([$this, $function_name])) {
      return;
    }
    $this->$function_name($entity, $new_researcher);
  }

  /**
   * Builds an updated entity alert.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity to create an alert for.
   * @param bool $new_researcher
   *   Boolean if emails should only send to new researchers.
   */
  public function buildUpdatedEntityAlert(EntityInterface $entity, bool $new_researcher = FALSE) {
    $entity_type = $entity->getEntityTypeId();
    $function_name = lcfirst(str_replace('_', '', ucwords("build_updated_{$entity_type}_alert", '_')));
    if (!is_callable([$this, $function_name])) {
      return;
    }
    $this->$function_name($entity, $new_researcher);
  }

  /**
   * Build a new alert for Rothamsted researcher.
   *
   * @param \Drupal\farm_rothamsted_researcher\Entity\RothamstedResearcherInterface $researcher
   *   The researcher entity.
   * @param bool $new_researcher
   *   Boolean if emails should only send to new researchers.
   */
  protected function buildNewRothamstedResearcherAlert(RothamstedResearcherInterface $researcher, bool $new_researcher = FALSE) {

    // Check the farm_user.
    $email = NULL;
    if ($user_email = $researcher->getNotificationEmail(TRUE, 'researcher')) {
      $email = $user_email;
    }

    // Exclude the previous farm_user email if it is the same.
    // Only send this email if the farm_user changed.
    if ($new_researcher && !$researcher->isNew()) {
      if ($researcher->getOriginal()->getNotificationEmail(TRUE, 'researcher') === $email) {
        $email = NULL;
      }
    }

    // Bail if no email.
    if (empty($email)) {
      return;
    }

    // Build email content.
    $entity_type_id = $researcher->getEntityTypeId();
    $label = $researcher->get('title')->isEmpty() ? "[$entity_type_id:name]" : "[$entity_type_id:title] [$entity_type_id:name]";
    $subject = "[site:name]: You have been added as a Researcher to FarmOS";
    $body[] = "[$entity_type_id:revision_user:entity:display-name] has added you as a Researcher to FarmOS. You can click here to view your profile:";
    $body[] = "$label: [$entity_type_id:url:absolute]";
    $body[] = "Please check the details are correct. If not, please amend them by clicking on the above link and pressing 'edit'.";
    $body[] = "You will continue to receive e-mail updates about this Research Profile. To change your alert preferences please click here: [configure-notifications]";
    $body[] = "If you have any questions or queries, please contact your FarmOS Data Administrator.";

    // Send mail.
    $params['subject_template'] = $subject;
    $params['body_template'] = $body;
    $this->sendMail($researcher, [$email], $params);
  }

  /**
   * Build an updated alert for Rothamsted researcher.
   *
   * @param \Drupal\farm_rothamsted_researcher\Entity\RothamstedResearcherInterface $researcher
   *   The researcher entity.
   */
  protected function buildUpdatedRothamstedResearcherAlert(RothamstedResearcherInterface $researcher) {

    // Check the farm_user.
    $email = NULL;
    if ($user_email = $researcher->getNotificationEmail(FALSE, 'researcher')) {
      $email = $user_email;
    }

    // Bail if no email.
    if (empty($email)) {
      return;
    }

    // Build email content.
    $entity_type_id = $researcher->getEntityTypeId();
    $label = $researcher->get('title')->isEmpty() ? "[$entity_type_id:name]" : "[$entity_type_id:title] [$entity_type_id:name]";
    $subject = "[site:name]: Update to your FarmOS Researcher Profile";
    $body[] = "[$entity_type_id:revision_user:entity:display-name] has edited your FarmOS Researcher Profile:";
    array_push($body, ...$this->getEntityFieldDifferences($researcher));
    $body[] = "To view your profile please click the link below:";
    $body[] = "$label: [$entity_type_id:url:absolute]";
    $body[] = "Please check the details are correct. If not, please amend them by clicking on the above link and pressing 'edit'.";
    $body[] = "You will continue to receive e-mail updates about this Research Profile. To change your alert preferences please click here: [configure-notifications]";
    $body[] = "If you have any questions or queries, please contact your FarmOS Data Administrator.";

    // Send mail.
    $params['subject_template'] = $subject;
    $params['body_template'] = $body;
    $this->sendMail($researcher, [$email], $params);
  }

  /**
   * Build a new alert for Rothamsted Proposal.
   *
   * @param \Drupal\farm_rothamsted_experiment_research\Entity\RothamstedProposalInterface $proposal
   *   The research proposal entity.
   * @param bool $new_researcher
   *   Boolean if emails should only send to new researchers.
   */
  protected function buildNewRothamstedProposalAlert(RothamstedProposalInterface $proposal, bool $new_researcher = FALSE) {

    // Get the researchers from the research proposal entity.
    // @phpstan-ignore argument.type
    $researchLeads = $this->getResearcherEmails($proposal->get('contact'), TRUE, 'proposal');
    // @phpstan-ignore argument.type
    $statisticians = $this->getResearcherEmails($proposal->get('statistician'), TRUE, 'proposal');
    // @phpstan-ignore argument.type
    $dataStewards = $this->getResearcherEmails($proposal->get('data_steward'), TRUE, 'proposal');

    if ($new_researcher && !$proposal->isNew()) {
      // @phpstan-ignore argument.type
      $researchLeads = array_diff($researchLeads, $this->getResearcherEmails($proposal->getOriginal()->get('contact'), TRUE, 'proposal'));
      // @phpstan-ignore argument.type
      $statisticians = array_diff($statisticians, $this->getResearcherEmails($proposal->getOriginal()->get('statistician'), TRUE, 'proposal'));
      // @phpstan-ignore argument.type
      $dataStewards = array_diff($dataStewards, $this->getResearcherEmails($proposal->getOriginal()->get('data_steward'), TRUE, 'proposal'));
    }

    // Merge all the emails into an array, limiting to non-duplicate values.
    $emails = array_unique(array_merge($researchLeads, $statisticians, $dataStewards));

    // Build email content.
    $entity_type_id = $proposal->getEntityTypeId();
    $subject = "[site:name]: [$entity_type_id:revision_user:entity:display-name] has added you to a Research Proposal in FarmOS";
    $body[] = "You have been added to the following Research Proposal by [$entity_type_id:revision_user:entity:display-name]: [$entity_type_id:name] [$entity_type_id:url:absolute]";
    $body[] = "You will continue to receive e-mail updates about this proposal. To change your alert preferences please click here: [configure-notifications]";
    $body[] = "If you have any questions or queries, please contact your FarmOS Data Administrator.";

    // Send mail.
    $params['subject_template'] = $subject;
    $params['body_template'] = $body;
    $this->sendMail($proposal, $emails, $params);

    // Send a second "Intention to Submit" email to all Reviewers not already
    // named on the proposal.
    // Don't send the "Intention to Submit" email if this was only triggered to
    // alert new researchers when the proposal is updated.
    if ($new_researcher) {
      return;
    }
    // Get emails for all research reviewers.
    $users = $this->entityTypeManager->getStorage('user')->loadByProperties([
      'status' => 1,
      'roles' => ['rothamsted_research_reviewer'],
    ]);
    $reviewer_emails = array_unique(array_map(function (UserInterface $user) {
      return $user->isBlocked() ? NULL : $user->getEmail();
    }, $users));

    // Do not include any users that received the previous update email.
    // Reviewers will not be reviewing a proposal they are named on.
    $reviewer_emails = array_diff($reviewer_emails, $emails);
    $body = [];
    $subject = "[site:name]: Intention to Submit A Proposal";
    $body[] = "[$entity_type_id:revision_user:entity:display-name] has added a draft proposal to FarmOS:";
    $body[] = "[$entity_type_id:name]: [$entity_type_id:url:absolute]";
    $body[] = "This e-mail is intended to alert you that the Researcher has created a draft proposal.";
    $body[] = "You will receive a separate e-mail once the Proposal has been submitted for review.";
    $body[] = "You are receiving this e-mail because you are named as an active Reviewer in FarmOS. If you have any questions or queries, please contact your FarmOS Data Administrator.";

    // Send mail.
    $params['subject_template'] = $subject;
    $params['body_template'] = $body;
    $this->sendMail($proposal, $reviewer_emails, $params);
  }

  /**
   * Build an updated alert for Rothamsted Proposal.
   *
   * @param \Drupal\farm_rothamsted_experiment_research\Entity\RothamstedProposalInterface $proposal
   *   The research proposal entity.
   */
  protected function buildUpdatedRothamstedProposalAlert(RothamstedProposalInterface $proposal) {

    // Get the researchers from the research proposal entity.
    // @phpstan-ignore argument.type
    $researchLeads = $this->getResearcherEmails($proposal->get('contact'), FALSE, 'proposal');
    // @phpstan-ignore argument.type
    $statisticians = $this->getResearcherEmails($proposal->get('statistician'), FALSE, 'proposal');
    // @phpstan-ignore argument.type
    $dataStewards = $this->getResearcherEmails($proposal->get('data_steward'), FALSE, 'proposal');

    // Merge all the emails into an array, limiting to non-duplicate values.
    $emails = array_unique(array_merge($researchLeads, $statisticians, $dataStewards));

    // Build email content.
    $entity_type_id = $proposal->getEntityTypeId();
    $subject = "[site:name]: Update to your Research Proposal in FarmOS";
    $body[] = "[$entity_type_id:revision_user:entity:display-name] has updated a FarmOS Research Proposal you are associated with:";
    array_push($body, ...$this->getEntityFieldDifferences($proposal));
    $body[] = "To view the Research Proposal please click the link below:";
    $body[] = "[$entity_type_id:name] [$entity_type_id:url:absolute]";
    $body[] = "You will continue to receive e-mail updates about this proposal. To change your alert preferences please click here: [configure-notifications]";
    $body[] = "If you have any questions or queries, please contact your FarmOS Data Administrator.";

    // Send mail.
    $params['subject_template'] = $subject;
    $params['body_template'] = $body;
    $this->sendMail($proposal, $emails, $params);

    // Also send email to research reviewers if the proposal is being submitted.
    $body = [];
    if ($proposal->getOriginal()->get('status')->value !== 'submitted' && $proposal->get('status')->value == 'submitted') {

      // Get emails for all research reviewers.
      $users = $this->entityTypeManager->getStorage('user')->loadByProperties([
        'status' => 1,
        'roles' => ['rothamsted_research_reviewer'],
      ]);
      $reviewer_emails = array_unique(array_map(function (UserInterface $user) {
        return $user->isBlocked() ? NULL : $user->getEmail();
      }, $users));

      // Do not include any users that received the previous update email.
      // Reviewers will not be reviewing a proposal they are named on.
      $reviewer_emails = array_diff($reviewer_emails, $emails);

      // Build email content.
      $entity_type_id = $proposal->getEntityTypeId();
      $subject = "[site:name]: New Proposal Submitted";
      $body[] = "[$entity_type_id:revision_user:entity:display-name] has added a new Proposal to FarmOS:";
      $body[] = "[$entity_type_id:name]: [$entity_type_id:url:absolute]";
      $body[] = "Please check the details and comment as appropriate.";
      $body[] = "You are receiving this email because you are named as an active Reviewer in FarmOS.";
      $body[] = "If you have any questions or queries, please contact your FarmOS Data Administrator.";

      // Send mail.
      $params['subject_template'] = $subject;
      $params['body_template'] = $body;
      $this->sendMail($proposal, $reviewer_emails, $params);
    }
  }

  /**
   * Build a new alert for Rothamsted Program.
   *
   * @param \Drupal\farm_rothamsted_experiment_research\Entity\RothamstedProgramInterface $program
   *   The program entity.
   * @param bool $new_researcher
   *   Boolean if emails should only send to new researchers.
   */
  protected function buildNewRothamstedProgramAlert(RothamstedProgramInterface $program, bool $new_researcher = FALSE) {

    // Get principal investigator emails.
    // @phpstan-ignore argument.type
    $emails = $this->getResearcherEmails($program->get('principal_investigator'), TRUE, 'program');
    if ($new_researcher && !$program->isNew()) {
      // @phpstan-ignore argument.type
      $old_emails = $this->getResearcherEmails($program->getOriginal()->get('principal_investigator'), TRUE, 'program');
      $emails = array_diff($emails, $old_emails);
    }

    // Build email content.
    $entity_type_id = $program->getEntityTypeId();
    $subject = "[site:name]: You have been named as a Principal Investigator on a Research Proposal";
    $body[] = "[$entity_type_id:revision_user:entity:display-name] has named you as a Principal Investigator on the following Research Program: [$entity_type_id:name] [$entity_type_id:url:absolute]";
    $body[] = "Please check the details are correct. If not, please amend them by clicking on the above link and pressing 'edit'.";
    $body[] = "You will continue to receive e-mail updates about this Research Program. To change your alert, preferences please click here: [configure-notifications]";
    $body[] = "If you have any questions or queries, please contact your FarmOS Data Administrator.";

    // Send mail.
    $params['subject_template'] = $subject;
    $params['body_template'] = $body;
    $this->sendMail($program, $emails, $params);
  }

  /**
   * Build an updated alert for Rothamsted Program.
   *
   * @param \Drupal\farm_rothamsted_experiment_research\Entity\RothamstedProgramInterface $program
   *   The program entity.
   */
  protected function buildUpdatedRothamstedProgramAlert(RothamstedProgramInterface $program) {

    // Get principal investigator emails.
    // @phpstan-ignore argument.type
    $emails = $this->getResearcherEmails($program->get('principal_investigator'), FALSE, 'program');

    // Build email content.
    $entity_type_id = $program->getEntityTypeId();
    $subject = "[site:name]: Update to your Research Program in FarmOS";
    $body[] = "[$entity_type_id:revision_user:entity:display-name] has edited a FarmOS Research Program you are associated with:";
    array_push($body, ...$this->getEntityFieldDifferences($program));
    $body[] = "To view the Research Program please click the link below:";
    $body[] = "[$entity_type_id:name] [$entity_type_id:url:absolute]";
    $body[] = "Please check the details are correct. If not, please amend them by clicking on the above link and pressing 'edit'.";
    $body[] = "You will continue to receive e-mail updates about this Research Program. To change your alert, preferences please click here: [configure-notifications]";
    $body[] = "If you have any questions or queries, please contact your FarmOS Data Administrator.";

    // Send mail.
    $params['subject_template'] = $subject;
    $params['body_template'] = $body;
    $this->sendMail($program, $emails, $params);
  }

  /**
   * Build a new alert for Rothamsted Experiment.
   *
   * @param \Drupal\farm_rothamsted_experiment_research\Entity\RothamstedExperimentInterface $experiment
   *   The experiment entity.
   * @param bool $new_researcher
   *   Boolean if emails should only send to new researchers.
   */
  protected function buildNewRothamstedExperimentAlert(RothamstedExperimentInterface $experiment, bool $new_researcher = FALSE) {
    $emails = $this->getExperimentResearcherEmails($experiment, $new_researcher);

    // Build email content.
    $entity_type_id = $experiment->getEntityTypeId();
    $subject = "[site:name]: [$entity_type_id:revision_user:entity:display-name] has added you to an Experiment in FarmOS";
    $body[] = "You have been added to the following Experiment by [$entity_type_id:revision_user:entity:display-name]: [$entity_type_id:name] [$entity_type_id:url:absolute]";
    $body[] = 'You are receiving this email because you are named on the above Experiment. To change your alert preferences please click here: [configure-notifications]';
    $body[] = "If you have any questions or queries, please contact your FarmOS Data Administrator.";

    $params['subject_template'] = $subject;
    $params['body_template'] = $body;
    $this->sendMail($experiment, $emails, $params);
  }

  /**
   * Build an updated alert for Rothamsted Experiment.
   *
   * @param \Drupal\farm_rothamsted_experiment_research\Entity\RothamstedExperimentInterface $experiment
   *   The experiment entity.
   */
  protected function buildUpdatedRothamstedExperimentAlert(RothamstedExperimentInterface $experiment) {
    $emails = $this->getExperimentResearcherEmails($experiment);

    // Build email content.
    $entity_type_id = $experiment->getEntityTypeId();
    $subject = "[site:name]: Update to your Experiment in FarmOS";
    $body[] = "[$entity_type_id:revision_user:entity:display-name] has edited an Experiment you are associated with in FarmOS:";
    array_push($body, ...$this->getEntityFieldDifferences($experiment));
    $body[] = "To view the Experiment please click the link below:";
    $body[] = "[$entity_type_id:name] [$entity_type_id:url:absolute]";
    $body[] = 'You are receiving this email because you are named on the above Experiment. To change your alert preferences please click here: [configure-notifications]';
    $body[] = "If you have any questions or queries, please contact your FarmOS Data Administrator.";

    $params['subject_template'] = $subject;
    $params['body_template'] = $body;
    $this->sendMail($experiment, $emails, $params);
  }

  /**
   * Build a new alert for Rothamsted Design.
   *
   * @param \Drupal\farm_rothamsted_experiment_research\Entity\RothamstedDesignInterface $design
   *   The design entity.
   * @param bool $new_researcher
   *   Boolean if emails should only send to new researchers.
   */
  protected function buildNewRothamstedDesignAlert(RothamstedDesignInterface $design, bool $new_researcher = FALSE) {

    $emails = $this->getDesignResearcherEmails($design, $new_researcher, TRUE);

    // Build email content.
    $entity_type_id = $design->getEntityTypeId();
    $subject = "[site:name]: [$entity_type_id:revision_user:entity:display-name] has added a Design to your Experiment in FarmOS";
    $body[] = "Experiment Name: \"[$entity_type_id:experiment:entity:name]\"";
    $body[] = "A Design has been added to the above Experiment by [$entity_type_id:revision_user:entity:display-name]:";
    $body[] = "[$entity_type_id:name] [$entity_type_id:url:absolute]";
    $body[] = "You are receiving this email because you are named on the above Experiment or because you have been nominated as a Statistician for this Experiment Design. To change your alert preferences please click here: [configure-notifications]";
    $body[] = "If you have any questions or queries, please contact your FarmOS Data Administrator.";

    // Send mail.
    $params['subject_template'] = $subject;
    $params['body_template'] = $body;
    $this->sendMail($design, $emails, $params);
  }

  /**
   * Build an updated alert for Rothamsted Design.
   *
   * @param \Drupal\farm_rothamsted_experiment_research\Entity\RothamstedDesignInterface $design
   *   The design entity.
   */
  protected function buildUpdatedRothamstedDesignAlert(RothamstedDesignInterface $design) {

    $emails = $this->getDesignResearcherEmails($design, FALSE, FALSE);

    // Build email content.
    $entity_type_id = $design->getEntityTypeId();
    $subject = "[site:name]: Update to your Experiment Design in FarmOS";
    $body[] = "[$entity_type_id:revision_user:entity:display-name] has edited an Experiment Design you are associated with in FarmOS:";
    $body[] = "Experiment Name: \"[$entity_type_id:experiment:entity:name]\"";
    array_push($body, ...$this->getEntityFieldDifferences($design));
    $body[] = "To view the Experiment Design please click the link below:";
    $body[] = "[$entity_type_id:name] [$entity_type_id:url:absolute]";
    $body[] = "You are receiving this email because you are named on the above Experiment or because you have been nominated as a Statistician for this Experiment Design. To change your alert preferences please click here: [configure-notifications]";
    $body[] = "If you have any questions or queries, please contact your FarmOS Data Administrator.";

    // Send mail.
    $params['subject_template'] = $subject;
    $params['body_template'] = $body;
    $this->sendMail($design, $emails, $params);
  }

  /**
   * Build a new alert for Plan.
   *
   * @param \Drupal\plan\Entity\PlanInterface $plan
   *   The plan entity.
   */
  protected function buildNewPlanAlert(PlanInterface $plan) {
    /** @var \Drupal\farm_rothamsted_experiment_research\Entity\RothamstedDesignInterface $design */
    $design = $plan->get('experiment_design')->entity;
    $emails = $this->getDesignResearcherEmails($design, FALSE, TRUE);

    // Build email content.
    $entity_type_id = $plan->getEntityTypeId();
    $subject = "[site:name]: [$entity_type_id:revision_user:entity:display-name] has added a Plan to your Experiment in FarmOS";
    $body[] = "Experiment Name: \"[$entity_type_id:experiment_design:entity:experiment:entity:name]\"";
    $body[] = "Experiment Design: \"[$entity_type_id:experiment_design:entity:name]\"";
    $body[] = "A Plan has been added to the above Experiment Design by [$entity_type_id:revision_user:entity:display-name]:";
    $body[] = "[$entity_type_id:name] [$entity_type_id:url:absolute]";
    $body[] = "You are receiving this email because you are named on the above Experiment or because you have been nominated as a Statistician for the Experiment Design. To change your alert preferences please click here: [configure-notifications]";
    $body[] = "If you have any questions or queries, please contact your FarmOS Data Administrator.";

    // Send mail.
    $params['subject_template'] = $subject;
    $params['body_template'] = $body;
    $this->sendMail($plan, $emails, $params);
  }

  /**
   * Build an updated alert for Plan.
   *
   * @param \Drupal\plan\Entity\PlanInterface $plan
   *   The plan entity.
   */
  protected function buildUpdatedPlanAlert(PlanInterface $plan) {
    /** @var \Drupal\farm_rothamsted_experiment_research\Entity\RothamstedDesignInterface $design */
    $design = $plan->get('experiment_design')->entity;
    $emails = $this->getDesignResearcherEmails($design, FALSE, FALSE);

    // Build email content.
    $entity_type_id = $plan->getEntityTypeId();
    $subject = "[site:name]: Update to your Study Plan in FarmOS";
    $body[] = "[$entity_type_id:revision_user:entity:display-name] has edited a Study Plan you are associated with in FarmOS:";
    $body[] = "Experiment Name: \"[$entity_type_id:experiment_design:entity:experiment:entity:name]\"";
    $body[] = "Experiment Design: \"[$entity_type_id:experiment_design:entity:name]\"";
    array_push($body, ...$this->getEntityFieldDifferences($plan));
    $body[] = "To view the Study Plan please click the link below:";
    $body[] = "[$entity_type_id:name] [$entity_type_id:url:absolute]";
    $body[] = "You are receiving this email because you are named on the above Experiment or because you have been nominated as a Statistician for the Experiment Design. To change your alert preferences please click here: [configure-notifications]";
    $body[] = "If you have any questions or queries, please contact your FarmOS Data Administrator.";

    // Send mail.
    $params['subject_template'] = $subject;
    $params['body_template'] = $body;
    $this->sendMail($plan, $emails, $params);
  }

  /**
   * Get the emails of the researchers of a design.
   *
   * @param \Drupal\farm_rothamsted_experiment_research\Entity\RothamstedDesignInterface $design
   *   The design entity.
   * @param bool $new_researcher
   *   Boolean if emails should only send to new researchers.
   * @param bool $force
   *   A boolean to enforce returning an email despite user preferences.
   *
   * @return array
   *   An array of researcher emails.
   */
  protected function getDesignResearcherEmails(RothamstedDesignInterface $design, bool $new_researcher = FALSE, bool $force = FALSE) {
    // Get the researcher and statistician from the research design entity.
    // @phpstan-ignore argument.type
    $researchers = $this->getExperimentResearcherEmails($design->get('experiment')->entity, FALSE, $force);
    // @phpstan-ignore argument.type
    $statisticians = $this->getResearcherEmails($design->get('statistician'), $force, 'experiment');
    if ($new_researcher && !$design->isNew()) {
      // @phpstan-ignore argument.type
      $old_stats = $this->getResearcherEmails($design->getOriginal()->get('statistician'), $force, 'experiment');
      $statisticians = array_diff($statisticians, $old_stats);
    }

    // Merge all the emails into an array, limiting to non-duplicate values.
    return array_unique(array_merge($researchers, $statisticians));
  }

  /**
   * Get the emails of the researchers of an experiment.
   *
   * @param \Drupal\farm_rothamsted_experiment_research\Entity\RothamstedExperimentInterface $experiment
   *   The experiment entity.
   * @param bool $new_researcher
   *   Boolean if emails should only send to new researchers.
   * @param bool $force
   *   A boolean to enforce returning an email despite user preferences.
   *
   * @return array
   *   An array of researcher emails.
   */
  protected function getExperimentResearcherEmails(RothamstedExperimentInterface $experiment, bool $new_researcher = FALSE, bool $force = FALSE) {
    // @phpstan-ignore argument.type
    $current_emails = $this->getResearcherEmails($experiment->get('researcher'), $force, 'experiment');

    if ($new_researcher && !$experiment->isNew()) {
      // @phpstan-ignore argument.type
      $old_emails = $this->getResearcherEmails($experiment->getOriginal()->get('researcher'), $force, 'experiment');
      return array_diff($current_emails, $old_emails);
    }

    return $current_emails;
  }

  /**
   * Get the emails of researchers.
   *
   * @param \Drupal\Core\Field\EntityReferenceFieldItemListInterface $field
   *   The field list containing the researchers.
   * @param bool $force
   *   A boolean to enforce returning an email despite user preferences.
   * @param string|null $notification_type
   *   An optional notification type to check if allowed.
   *
   * @return array
   *   An array of researcher emails.
   */
  protected function getResearcherEmails(EntityReferenceFieldItemListInterface $field, bool $force = FALSE, ?string $notification_type = NULL) {
    // @phpstan-ignore argument.type
    return array_map(function (RothamstedResearcherInterface $researcher) use ($notification_type) {
      return $researcher->getNotificationEmail(TRUE, $notification_type);
    }, $field->referencedEntities());
  }

  /**
   * Helper function to get log experiment emails.
   *
   * Returns user emails associated with an experiment that the log references.
   *
   * @param \Drupal\log\Entity\LogInterface $log
   *   The log entity.
   *
   * @return array
   *   Array of emails.
   */
  protected function getLogExperimentEmails(LogInterface $log) {

    $emails = [];

    // First, include owner emails.
    if (!$log->get('owner')->isEmpty()) {
      $owner_emails = array_map(function (UserInterface $user) {
        if ($user->get('rothamsted_notification_log')->value) {
          return $user->isBlocked() ? NULL : $user->getEmail();
        }
        return NULL;
      }, $log->get('owner')->referencedEntities());
      array_push($emails, ...$owner_emails);
    }

    // Query plans that the log references (asset, location or plot).
    $asset_ids = array_column($log->get('asset')->getValue(), 'target_id');
    $location_ids = array_column($log->get('location')->getValue(), 'target_id');
    $all_asset_ids = array_merge($asset_ids, $location_ids);

    // Bail if the log does not reference any asset.
    if (empty($all_asset_ids)) {
      return $emails;
    }

    // Query for experiment plans that include this asset.
    $query = $this->entityTypeManager->getStorage('plan')->getQuery()
      ->accessCheck(TRUE)
      ->condition('type', 'rothamsted_experiment')
      ->condition('experiment_design.entity:rothamsted_design.experiment', NULL, 'IS NOT NULL');
    $or_group = $query->orConditionGroup()
      ->condition('plot.entity:asset', $all_asset_ids, 'IN')
      ->condition('asset.entity:asset', $all_asset_ids, 'IN')
      ->condition('location.entity:asset', $all_asset_ids, 'IN');
    $plan_ids = $query
      ->condition($or_group)
      ->execute();
    $plan_storage = $this->entityTypeManager->getStorage('plan');
    $plans = $plan_storage->loadMultiple($plan_ids);

    // Do not send email if there are no matching plans.
    if (empty($plans)) {
      return $emails;
    }

    // Collect experiment emails for each plan.
    foreach ($plans as $plan) {

      // Get the design.
      $designs = $plan->get('experiment_design')->referencedEntities();
      if (empty($designs)) {
        continue;
      }

      // Get the experiment.
      $design = reset($designs);
      $experiments = $design->get('experiment')->referencedEntities();
      if (empty($experiments)) {
        continue;
      }

      // Check for matching researcher.
      $experiment = reset($experiments);
      $researcher_emails = array_map(function (RothamstedResearcherInterface $researcher) {
        return $researcher->getNotificationEmail(FALSE, 'log');
      }, $experiment->get('researcher')->referencedEntities());
      array_push($emails, ...$researcher_emails);
    }

    return $emails;
  }

  /**
   * Sends a mail.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity that the mail is about.
   * @param array $emails
   *   The recipient emails.
   * @param array $params
   *   An array of parameters for the mail.
   */
  protected function sendMail(EntityInterface $entity, array $emails, array $params = []) {

    // Do not send updates to the current user.
    if ($current_user_email = $this->currentUser->getEmail()) {
      $emails = array_diff($emails, [$current_user_email]);
    }
    $emails = array_unique(array_filter($emails));

    // Bail if there is no one to send an email to.
    if (empty($emails)) {
      return;
    }

    // Set the entity param.
    $params['entity'] = $entity;

    // Delegate to farm_rothamsted_notification.
    $this->mailManager->mail('farm_rothamsted_notification', 'entity_template', implode(', ', $emails), 'en', $params);
  }

  /**
   * Helper function to build a list of changed field values.
   *
   * @param \Drupal\Core\Entity\FieldableEntityInterface $entity
   *   The entity with fields.
   * @param array $excluded_fields
   *   Array of fields to exclude. Defaults to sensible list.
   *
   * @return string[]
   *   A string describing the changed fields.
   */
  protected function getEntityFieldDifferences(FieldableEntityInterface $entity, array $excluded_fields = []): array {

    // Get changed fields.
    $all_field_changes = farm_rothamsted_notification_compare_entity_fields($entity->toArray(), $entity->getOriginal()->toArray());
    $excluded_fields = !empty($excluded_fields) ? $excluded_fields : [
      'comment',
      'changed',
      'revision_created',
      'revision_default',
      'revision_id',
      'revision_log_message',
      'revision_translation_affected',
      'revision_user',
    ];
    $changed_fields = array_diff($all_field_changes, $excluded_fields);
    $changed_field_message = "No field changes.";
    if (!empty($changed_fields)) {
      $field_labels = [];
      foreach ($changed_fields as $field) {
        $field_labels[] = $entity->get($field)->getFieldDefinition()->getLabel();
      }
      $field_label_text = implode(', ', $field_labels);
      $changed_field_message = "The following data fields have been changed: $field_label_text";
    }

    // Add revision message.
    $revision_message = "Revision message: None";
    if ($entity instanceof RevisionLogInterface && $message = $entity->getRevisionLogMessage()) {
      $revision_message = "Revision message: $message";
    }

    return [$changed_field_message, $revision_message];
  }

}
