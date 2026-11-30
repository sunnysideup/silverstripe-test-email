<?php

declare(strict_types=1);

namespace Sunnysideup\EmailTest\Tasks;

use Override;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use SilverStripe\PolyExecution\PolyOutput;
use Exception;
use SilverStripe\Control\Email\Email;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Convert;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Core\Kernel;
use SilverStripe\Dev\BuildTask;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use SilverStripe\Control\Director;
use SilverStripe\Security\Permission;

/**
 * @internal
 * @coversNothing
 */
class SendMailTest extends BuildTask
{
    protected string $title = 'Test if emails are working';

    protected static string $description = 'Sends a test email using multiple methods (raw PHP mail, SilverStripe Email) to verify your mail configuration.';

    protected static string $commandName = 'testemail';

    /**
     * By default test emails can only be sent to addresses at the domain of this site
     * (and the admin email domain / allowed_recipient_domains). Set to true to allow any recipient.
     */
    private static bool $allow_any_recipient = false;

    /**
     * e.g. ['example.com'] - extra domains that can receive test emails.
     */
    private static array $allowed_recipient_domains = [];

    #[Override]
    public function getOptions(): array
    {
        return [
            new InputOption('from', 'F', InputOption::VALUE_OPTIONAL, 'From email address'),
            new InputOption('to', 't', InputOption::VALUE_OPTIONAL, 'To email address'),
            new InputOption('subject', 's', InputOption::VALUE_OPTIONAL, 'Email subject', 'testing email'),
            new InputOption('message', 'm', InputOption::VALUE_OPTIONAL, 'Email message body', 'Message goes here'),
        ];
    }

    protected function execute(InputInterface $input, PolyOutput $output): int
    {
        // explicitly: only for the command line or ADMIN
        if (! Director::is_cli() && ! Permission::check('ADMIN')) {
            $output->writeln('This test is only available from the command line or for ADMIN users.');

            return Command::FAILURE;
        }

        /** @var Kernel $kernel */
        $kernel = Injector::inst()->get(Kernel::class);
        $kernel->setEnvironment('dev');

        $adminEmail = Config::inst()->get(Email::class, 'admin_email');
        if (is_array($adminEmail)) {
            $keys = array_keys($adminEmail);
            $adminEmail = array_pop($keys);
        }

        $from    = $input->getOption('from')    ?: $adminEmail;
        $to      = $input->getOption('to')      ?: $adminEmail;
        $subject = $input->getOption('subject') ?: 'testing email';
        $message = $input->getOption('message') ?: 'Message goes here';

        foreach ([$from, $to, $subject] as $headerValue) {
            if (preg_match('/[\r\n]/', (string) $headerValue)) {
                $output->writeln('Line breaks are not allowed in from, to or subject.');

                return Command::FAILURE;
            }
        }

        if (! $this->recipientIsAllowed((string) $to, $adminEmail)) {
            $output->writeln("This recipient is not allowed. Test emails can only be sent to addresses at this site's own domain (or set " . static::class . '.allow_any_recipient to true).');

            return Command::FAILURE;
        }

        $mailProvider = Injector::inst()->get(MailerInterface::class);

        $output->writeln('from: ' . Convert::raw2att((string) $from));
        $output->writeln('to: ' . Convert::raw2att((string) $to));
        $output->writeln('subject: ' . Convert::raw2att((string) $subject));
        $output->writeln('message: ' . Convert::raw2att((string) $message));
        $output->writeln('Change values like this: sake dev/tasks/testemail --to=a@b.com --from=c@d.com --subject=test --message=hello');

        $output->writeln('==========================');
        $output->writeln('Outcome');
        $output->writeln('==========================');

        // Attempt 1: raw PHP mail()
        $outcome = mail((string) $to, $subject . ' raw mail', (string) $message);
        $output->writeln('PHP mail sent: ' . ($outcome ? 'CHECK EMAIL TO VERIFY' : 'NO'));

        // Attempt 2: SilverStripe sendPlain()
        try {
            $email = Email::create($from, $to, $subject . ' silverstripe message', $message);
            $email->sendPlain();
            $outcome = true;
        } catch (Exception $exception) {
            $outcome = false;
            $output->writeForHtml('<div>Mail send error: <span style="color:red">' . Convert::raw2xml($exception->getMessage()) . '</span></div>');
        }

        $output->writeln('Silverstripe e-mail #1 sent: ' . ($outcome === false ? 'NO' : 'CHECK EMAIL TO VERIFY'));
        $output->writeln('Mail Service Provider: ' . $mailProvider::class);

        // Attempt 3: SilverStripe send() with text()
        $output->writeln('Attempt #2');

        $email = Email::create($from, $to, $subject);
        $email->text('My plain text email content');
        try {
            $email->send();
            $outcome = true;
        } catch (TransportExceptionInterface $transportException) {
            $outcome = false;
            $output->writeForHtml('<div>Mail send error: <span style="color:red">' . Convert::raw2xml($transportException->getMessage()) . '</span></div>');
        }

        $output->writeln('Silverstripe e-mail #2 sent: ' . ($outcome === false ? 'NO' : 'CHECK EMAIL TO VERIFY'));
        $output->writeln('Mail Service Provider: ' . $mailProvider::class);

        return Command::SUCCESS;
    }

    protected function recipientIsAllowed(string $to, $adminEmail): bool
    {
        if ((bool) $this->config()->get('allow_any_recipient')) {
            return true;
        }

        // one address only
        $to = trim($to);
        if (! filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        $domain = strtolower(substr(strrchr($to, '@'), 1));
        $allowed = (array) $this->config()->get('allowed_recipient_domains');
        $host = strtolower((string) Director::host());
        $allowed[] = (string) preg_replace('#^www\.#', '', $host);
        if (is_string($adminEmail) && str_contains($adminEmail, '@')) {
            $allowed[] = substr(strrchr($adminEmail, '@'), 1);
        }

        foreach ($allowed as $allowedDomain) {
            $allowedDomain = strtolower(trim((string) $allowedDomain));
            if ($allowedDomain !== '' && ($domain === $allowedDomain || str_ends_with($domain, '.' . $allowedDomain))) {
                return true;
            }
        }

        return false;
    }
}
