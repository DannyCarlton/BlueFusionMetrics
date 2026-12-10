# Mail

**Access** > **Mail** lists the mail this site sent, or tried to send, in the last days, and sends again a mail that failed. Whoever may change the site's settings (the Owner always, and Admin unless your site changed it) sees it. How the site sends mail is set in config.php, the site's settings {=file} (see [Sending mail](help:mail-setup)).

## What the page shows

- How many mails were **sent**, how many are **waiting**, and how many **failed**.
- **Failed**: each mail that could not be sent: **When**, **To**, **Kind**, **Subject** and **Why it failed**. The site tries each mail 3 times over about half an hour before it counts as failed.
- **Sent and waiting**: every other mail, with the same columns and its **State**: when it was sent, or how many tries so far and why they failed. **Previous** and **Next** page through a long list.

The line at the top says how many days are listed and which time zone the times are in. When mail is not set up on the site, the page says so at the top: nothing is sent, so invitations, reset links and notices reach nobody. To set it up, follow [Sending mail](help:mail-setup), or ask your technical helper to.

## To send a failed mail again

1. Click **Access** > **Mail**.
2. Under **Failed**, click **Send again** on the mail's line.

It goes back in the queue as it was written, to the same address. A mail whose text is no longer kept says **Text no longer kept** and cannot be sent again.

## Good to know

- The page only reports. What each person is sent is their own choice on **Email me about** (see [Notifications and following](help:notifications)).
- A failed mail may be the address's fault: check the person's contact address on [People](help:people).
