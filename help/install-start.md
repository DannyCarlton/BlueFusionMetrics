# Start here: putting the site on the web

Before anyone can use BlueFusionMetrics, it has to be put on the web. You do this once. There are two ways: the setup does most of it for you, or you do it all by hand.

## What you need first

- **A web host.** A web host is a company you pay to keep a website on the internet, such as the company that runs your family's or your group's website now. The host gives you a **control panel**: the page where you log in to manage your website. Many hosts use a control panel called **cPanel**. You need the name and password you use to log in to it.
- **The right kind of hosting.** Most hosts have it, but it is worth asking first. You can send your host's help desk this question, word for word: "Does my hosting include PHP 8.1 or newer and a MariaDB database?" If they say yes, you are ready. If they say no, ask them to add the two things the question names to your plan, or to move you to a plan that has both. If they offer only MySQL (another kind of database, the place where a website keeps what it stores), ask for MariaDB anyway: BlueFusionMetrics has not been tested with MySQL.

## The quick way: the setup

For most people this is the one to take. You upload one small {=file} into your website's {=folder} and open it in your web browser. It asks where the site should go, such as yourfamily.com/school, then downloads BlueFusionMetrics and puts it in place. The website you have now stays as it is.

Go to https://bluefusionmetrics.com/setup and follow the three steps there. Then come back here for step 2 below.

If the setup says that it cannot do this on your host, or if you would rather do everything yourself, take the way by hand: [Installing](help:install) shows every step. For that you also need the BlueFusionMetrics download, one zip {=file} (a single {=file} that holds many others), from https://bluefusionmetrics.com/download: click the newest version's zip, and your browser saves it in your Downloads {=folder}.

Not sure what fits you? https://bluefusionmetrics.com/install asks what you have, and shows the way.

## The steps, in order

1. **Install the site**, with the setup or [by hand](help:install). Either way you make an empty database (the place where the site keeps everything it stores) and answer a few questions in your web browser.
2. **[Set up email](help:mail-setup).** The site sends email for things like "I forgot my password". The installer asks for your host's mail settings on its last page, or you can skip that and do it later. To have email working from the first day, get those settings ready before you open the installer: [Sending mail](help:mail-setup) says where to find them.
3. **[Make sure you have backups](help:backups).** A backup is a saved copy of everything, in case something goes wrong. Do this before anyone starts relying on the site.

That is all you need to start. Later, you may want these:

- [Updates](help:updates): when a new version of BlueFusionMetrics comes out, the site tells its Owner and installs it with one click. [Upgrading](help:upgrading) shows how to do it by hand, when the site cannot.
- [Running work on a schedule](help:cron), if reminder emails must go out at an exact time.
- [Moving over from ProjectPier](help:import-projectpier), only if you used ProjectPier before.

## After it is installed

Everything else is done inside the site itself, by clicking **Access** in the top bar. See [Start here: running the site](help:site-start).

## Getting help from an AI assistant

If you use a chat assistant such as ChatGPT, Claude or Gemini, it can walk you through these pages one step at a time. The download (https://bluefusionmetrics.com/download) has two {=files} for it, in a {=folder} called ai-help:

- **SETUP-HELPER.md** tells the assistant how to help you: one step at a time, waiting for you, asking what your screen shows instead of guessing.
- **START-PROMPT.txt** holds a few lines to start the conversation.

First, put the ai-help {=folder} where you can find it:

1. Open your Downloads {=folder} and find the BlueFusionMetrics zip (its name looks like bluefusionmetrics-1.2.1.zip).
2. On Windows: double-click the zip. It opens like a {=folder}, with one {=folder} inside, named like the zip (bluefusionmetrics-1.2.1). Double-click that {=folder}, then double-click the extras {=folder} inside it. You now see the ai-help {=folder}. Drag it onto your desktop.
3. On a Mac: double-click the zip. A {=folder} named like the zip (bluefusionmetrics-1.2.1) appears beside it in Downloads. Double-click that {=folder}, then the extras {=folder} inside it. Drag the ai-help {=folder} onto your desktop.

Your desktop now has an ai-help {=folder} holding SETUP-HELPER.md and START-PROMPT.txt. Then start the chat:

1. Open a new chat with the assistant.
2. Attach SETUP-HELPER.md: click the paper clip or + button beside the box where you type. If a small menu opens first, click the choice that uploads or adds {=files}. In the window that opens, click Desktop, double-click the ai-help {=folder}, click SETUP-HELPER.md, and click **Open**.
3. On your desktop, open the ai-help {=folder} and double-click START-PROMPT.txt. It opens in Notepad (Windows) or TextEdit (Mac). Press Ctrl+A, then Ctrl+C, to copy all of its text (on a Mac, Command+A, then Command+C).
4. Click in the chat's box, press Ctrl+V (on a Mac, Command+V) to paste, and send it. The assistant takes it from there.

If your assistant has no paper clip or + button, it cannot take attachments. Then paste the text of START-PROMPT.txt as in steps 3 and 4, but do not send it yet. Open SETUP-HELPER.md the same way: on Windows, right-click it, click **Open with**, then **Notepad**; on a Mac, right-click it, click **Open With**, then **TextEdit**. Copy all of its text, paste it under the first text in the chat's box, and send both together.

Two rules, whatever the assistant says:

- **Never give it a password**, the installer's code from install-token.txt, or the text of config.php (the site's settings {=file}). Type those yourself, where the steps say. The assistant is told never to ask; if it does, do not answer.
- **These help pages win.** If the assistant tells you something different from these pages, follow the pages.

The ai-help {=folder} also has AGENTS.md, for a technical helper whose AI tool works directly on your hosting.

## When to ask for help

Most of these pages end with a part called **For a technical helper**. You can skip it. It is for unusual hosts, or for someone who runs their own web server (the computer a website runs on). Whenever a page says to ask a technical helper, ask your host's help desk first: they can often do the step for you. If they cannot, a friend or relative who builds websites can usually do it in a few minutes.

## For a technical helper

- **PHP 8.1 to 8.5**, with pdo_mysql, mbstring, json, tokenizer, openssl, dom, fileinfo, zlib and gd (with JPEG, PNG, GIF and WebP). Optional: sodium (without it, Ed25519 passkeys are refused). PHP 8.1 and 8.2 work but get no security fixes any more, and the installer warns about it.
- **MariaDB 10.2.1 or newer.** MySQL has not been tested; the installer warns if it finds it. The character set and collation are chosen by the site.
- **Apache** with mod_rewrite, reading the package's .htaccess {=files} (AllowOverride All on public). Other web servers are not supported.
- **Command-line tools** are in bin. Run each from the package's {=folder} as the web server's user, with the same PHP the site uses: set-password.php (the way back in for an Owner locked out), set-owner.php (--owner=yes or no), migrate.php --status, cron.php, file-check.php, search-reindex.php, log-prune.php (--dry-run counts only) and projectpier-import.php. On a server holding several accounts, a tool that works on one account takes --account= and the account's short name. INSTALL.md at the top of the package has the same in brief.
