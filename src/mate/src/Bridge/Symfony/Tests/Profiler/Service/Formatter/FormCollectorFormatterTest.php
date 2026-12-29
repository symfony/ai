<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\AI\Mate\Bridge\Symfony\Tests\Profiler\Service\Formatter;

use PHPUnit\Framework\TestCase;
use Symfony\AI\Mate\Bridge\Symfony\Profiler\Service\Formatter\FormCollectorFormatter;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\ClearableErrorsInterface;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\DataCollector\FormDataCollector;
use Symfony\Component\Form\Extension\DataCollector\FormDataExtractor;
use Symfony\Component\Form\Extension\DataCollector\Proxy\ResolvedTypeFactoryDataCollectorProxy;
use Symfony\Component\Form\Extension\DataCollector\Type\DataCollectorTypeExtension;
use Symfony\Component\Form\Extension\Validator\ValidatorExtension;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\Forms;
use Symfony\Component\Form\FormView;
use Symfony\Component\Form\ResolvedFormTypeFactory;
use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Constraints\EqualTo;
use Symfony\Component\Validator\Constraints\LessThan;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Validation;

/**
 * @author Sandip Vanodiya <sandip.vanodiya.spaceo@gmail.com>
 */
final class FormCollectorFormatterTest extends TestCase
{
    private FormDataCollector $collector;
    private FormFactoryInterface $factory;

    protected function setUp(): void
    {
        $this->collector = new FormDataCollector(new FormDataExtractor());
        $this->factory = Forms::createFormFactoryBuilder()
            ->setResolvedTypeFactory(new ResolvedTypeFactoryDataCollectorProxy(new ResolvedFormTypeFactory(), $this->collector))
            ->addExtension(new ValidatorExtension(Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator()))
            ->addTypeExtension(new DataCollectorTypeExtension($this->collector))
            ->getFormFactory();
    }

    public function testRenderedFormListsMessageTemplates()
    {
        $form = $this->submitTransfer();
        $form->get('email')->addError(new FormError('Mail 7 of "Anna" is above 5.', 'Mail 7 of "Anna" is above {{ limit }}.', ['{{ limit }}' => 5]));
        $form->createView();

        $this->assertSame([
            'form_count' => 1,
            'error_count' => 5,
            'forms' => [['name' => 'transfer', 'type' => FormType::class, 'submitted' => true, 'valid' => false]],
            'forms_truncated' => false,
            'errors' => [
                ['field' => 'transfer[token]', 'message' => 'This value should not be blank.', 'violation_path' => 'children[token].data'],
                ['field' => 'transfer[email]', 'message' => 'The address {{ value }} is not valid.', 'violation_path' => 'data.email'],
                ['field' => 'transfer[email]', 'message' => 'Mail *** of *** is above {{ limit }}.', 'violation_path' => null],
                ['field' => 'transfer[amount]', 'message' => 'This value should be less than {{ compared_value }}.', 'violation_path' => 'data.amount'],
                ['field' => 'transfer[shares][1]', 'message' => 'Please enter an integer.', 'violation_path' => 'children[shares].children[1]'],
            ],
            'errors_truncated' => false,
        ], $this->format());
    }

    public function testFormWithoutViewMasksMessages()
    {
        $this->submitTransfer();

        $result = $this->format();

        $this->assertFalse($result['forms'][0]['valid']);
        $this->assertSame([
            ['field' => 'transfer[token]', 'message' => 'This value should not be blank.', 'violation_path' => 'children[token].data'],
            ['field' => 'transfer[email]', 'message' => 'The address *** is not valid.', 'violation_path' => 'data.email'],
            ['field' => 'transfer[amount]', 'message' => 'This value should be less than ***', 'violation_path' => 'data.amount'],
            ['field' => 'transfer[shares][1]', 'message' => 'Please enter an integer.', 'violation_path' => 'children[shares].children[1]'],
        ], $result['errors']);
    }

    public function testFormWithoutViewMasksQuotedValueContainingQuotes()
    {
        $this->factory->createNamed('confirm', TextType::class, null, ['constraints' => new EqualTo('pa"hunter secretword')])->submit('other');

        $this->assertSame(['This value should be equal to ***.'], array_column($this->format()['errors'], 'message'));
    }

    public function testErrorAfterClearErrorsStaysOnItsForm()
    {
        $form = $this->factory->createNamedBuilder('contact')->add('token', HiddenType::class, ['constraints' => new NotBlank()])->getForm()->submit([]);
        $this->assertInstanceOf(ClearableErrorsInterface::class, $form);
        $form->clearErrors();
        $form->addError(new FormError('Closed.'));
        $form->createView();

        $this->assertSame(['contact'], array_column($this->format()['errors'], 'field'));
    }

    public function testFieldsWithTheSameIdKeepTheirErrors()
    {
        $builder = $this->factory->createNamedBuilder('');
        $builder->add($builder->create('a', FormType::class)->add('b', null, ['constraints' => new NotBlank()]));
        $builder->add('a_b', null, ['constraints' => new NotBlank()]);
        $builder->getForm()->submit([]);

        $this->assertSame(['a[b]', 'a_b'], array_column($this->format()['errors'], 'field'));
    }

    public function testSubmittedFormsComeFirst()
    {
        $this->factory->createNamed('search')->createView();
        $this->factory->createNamed('contact')->submit([])->createView();

        $this->assertSame([
            ['name' => 'contact', 'type' => FormType::class, 'submitted' => true, 'valid' => true],
            ['name' => 'search', 'type' => FormType::class, 'submitted' => false, 'valid' => null],
        ], $this->format()['forms']);
    }

    public function testFormWithFailingFieldRemovedFromViewIsNotValid()
    {
        $type = new class extends AbstractType {
            public function finishView(FormView $view, FormInterface $form, array $options): void
            {
                unset($view->children['name']);
            }
        };
        $this->factory->createNamedBuilder('contact', $type::class)->add('name', null, ['constraints' => new NotBlank()])->getForm()->submit([])->createView();

        $this->assertFalse($this->format()['forms'][0]['valid']);
    }

    public function testFormatTruncatesFormsAndErrors()
    {
        for ($i = 0; $i < 51; ++$i) {
            $this->factory->createNamed('form_'.$i, FormType::class, null, ['constraints' => new NotBlank()])->submit([]);
        }

        $result = $this->format();

        $this->assertSame(['form_count' => 51, 'error_count' => 51], (new FormCollectorFormatter())->getSummary($this->collector));
        $this->assertCount(50, $result['forms']);
        $this->assertTrue($result['forms_truncated']);
        $this->assertCount(50, $result['errors']);
        $this->assertTrue($result['errors_truncated']);
    }

    public function testRegisteredInProfilerConfiguration()
    {
        $container = new ContainerBuilder();
        $loader = new PhpFileLoader($container, new FileLocator());
        $loader->load(\dirname(__DIR__, 4).'/config/config.php');

        $this->assertTrue($container->getDefinition(FormCollectorFormatter::class)->hasTag('ai_mate.profiler_collector_formatter'));
    }

    private function submitTransfer(): FormInterface
    {
        $transfer = new class {
            public float $balance = 1520.75;
            #[Email(message: 'The address {{ value }} is not valid.')]
            public ?string $email = null;
            #[LessThan(propertyPath: 'balance')]
            public ?float $amount = null;
            /** @var array<int|null> */
            public array $shares = [];
            public ?string $token = null;
        };

        return $this->factory->createNamedBuilder('transfer', FormType::class, $transfer, ['data_class' => $transfer::class])
            ->add('email')
            ->add('amount', NumberType::class)
            ->add('shares', CollectionType::class, ['entry_type' => IntegerType::class, 'allow_add' => true])
            ->add('token', HiddenType::class, ['constraints' => new NotBlank()])
            ->getForm()
            ->submit(['email' => 'anna.schmidt@', 'amount' => '2000', 'shares' => ['1', 'two']]);
    }

    /**
     * @return array<string, mixed>
     */
    private function format(): array
    {
        $this->collector = unserialize(serialize($this->collector));

        return (new FormCollectorFormatter())->format($this->collector);
    }
}
