# {Files} and kinds of {files}

Two tabs under **Access** say how large uploads may be, whether {files} can be opened by people without a login, and which kinds of {=file} may be uploaded at all. Whoever may change the site's settings (the Owner always, and Admin unless your site changed it) sees them.

## Sizes and links: the {Files} tab

1. Click **Access** > **{Files}**.
2. Under **Sizes**, set **Largest {=file} (MB)**, the largest upload anyone can make, and **Space for all {=files} (MB)**, the most space all uploads together may take (0 means no limit). The line under the first says whether your host (the company that keeps the site on the internet) sets a lower limit; the line under the second, how much space is in use now.
3. Under **Links for people without a login**, choose **Off** or **On**. With **On**, people who may change the {files} of each {project} can make a link that opens one {=file} without logging in (see [{Files} and {folders}](help:files)). Set **Days a link works**, 1 to 90.
4. Click **Save**.

Choosing **Off** stops every link already made. A new number of days applies to new links; links already made keep their end date.

Under the form, **What this server can do** (the server is the computer at your host where the site runs) reports the largest picture shown on pages, whether {files} are checked for viruses, and how many {files} are waiting to be checked. When virus checking is on, nobody can download a new {=file} until it has been checked; when it is off, {files} can be downloaded at once. These are set in config.php, the site's settings {=file} (see [config.php](help:config)).

## Which kinds may be uploaded: the {=File} kinds tab

A {=file}'s kind is the ending of its name, such as pdf or jpg. Every {=file} is also checked: its content must be what its ending says.

### To stop a kind being uploaded

1. Click **Access** > **{=File} kinds**.
2. Under **Accepted from the start**, untick the kind.
3. Click **Save**.

A kind switched off is marked **off**. {Files} already uploaded are not changed. Tick it again and save to accept it again.

### To accept a kind that is not on the list

1. Under **Add a kind**, type its **Ending**, without the dot (stl, say).
2. Click **Add**.

The page says **Added.** A {=file} of an added kind is never shown inside a page: clicking it always downloads it. The site does not check its content, except to make sure it is not one of the kinds refused here. It is listed under **Added on this site**; **Remove** on its line stops it being accepted.

### Kinds accepted only after a warning

Some kinds can harm the computers of people who open them. They are listed under **Accepted only after a warning**, each with the danger it carries.

1. Click **Add** and the kind's name (or, for some, the group's name).
2. Read the warning, and tick **I have read this and want** (the kind) **accepted on this site**.
3. Click **Add it**.

The Site log keeps what was shown.

### Never accepted

The kinds under **Never accepted** can run on the server, or act on a computer that only shows them. Nobody can add them, and a name carrying one of these endings anywhere (report.php.pdf) is refused too.

## Good to know

- The server's own upload limit (in php.ini) can be lower than **Largest {=file} (MB)**; the page says so when it is, and your technical helper can raise it.
- Each change is in the [Site log](help:site-log).
