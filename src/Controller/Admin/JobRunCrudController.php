<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\JobRun;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IdField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\NumberField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\ChoiceFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\DateTimeFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\TextFilter;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
final class JobRunCrudController extends AbstractCrudController
{
    private const STATUS = [
        'Em execução' => JobRun::STATUS_RUNNING,
        'Sucesso' => JobRun::STATUS_SUCCESS,
        'Falhou' => JobRun::STATUS_FAILED,
    ];

    public static function getEntityFqcn(): string
    {
        return JobRun::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('Execução')
            ->setEntityLabelInPlural('Execuções do agendador')
            ->setPageTitle(Crud::PAGE_INDEX, 'Execuções do agendador')
            ->setPageTitle(Crud::PAGE_DETAIL, 'Detalhes da execução')
            ->setDefaultSort(['startedAt' => 'DESC'])
            ->setSearchFields(['command', 'input', 'origem', 'error'])
            ->setPaginatorPageSize(50);
    }

    public function configureFields(string $pageName): iterable
    {
        yield IdField::new('id')->onlyOnDetail();
        yield DateTimeField::new('startedAt', 'Início')->setFormat('dd/MM/yyyy HH:mm:ss');
        yield TextField::new('command', 'Comando');
        yield TextField::new('input', 'Entrada');
        yield ChoiceField::new('status', 'Status')
            ->setChoices(self::STATUS)
            ->renderAsBadges([
                JobRun::STATUS_RUNNING => 'warning',
                JobRun::STATUS_SUCCESS => 'success',
                JobRun::STATUS_FAILED => 'danger',
            ]);
        yield TextField::new('origem', 'Origem');
        yield IntegerField::new('durationMs', 'Duração (ms)');
        yield DateTimeField::new('finishedAt', 'Fim')->setFormat('dd/MM/yyyy HH:mm:ss')->onlyOnDetail();
        yield IntegerField::new('exitCode', 'Código de saída')->onlyOnDetail();
        yield NumberField::new('memoryPeakMb', 'Memória pico (MB)')->onlyOnDetail();
        yield TextareaField::new('error', 'Erro')->onlyOnDetail();
    }

    public function configureFilters(Filters $filters): Filters
    {
        return $filters
            ->add(TextFilter::new('command', 'Comando'))
            ->add(ChoiceFilter::new('status', 'Status')->setChoices(self::STATUS))
            ->add(TextFilter::new('origem', 'Origem'))
            ->add(DateTimeFilter::new('startedAt', 'Início'));
    }

    public function configureActions(Actions $actions): Actions
    {
        return $actions
            ->disable(Action::NEW, Action::EDIT, Action::DELETE, Action::BATCH_DELETE)
            ->add(Crud::PAGE_INDEX, Action::DETAIL);
    }
}
