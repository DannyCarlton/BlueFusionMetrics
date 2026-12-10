# Search settings

Search finds things in a list the site keeps beside them: a copy of the words of the site's {projects}, {items}, {discussions}, {comments}, {files} and {folders}. **Access** > **Search** shows how that list stands, and rebuilds it. Whoever may change the site's settings (the Owner always, and Admin unless your site changed it) sees it. How searching itself works is in [Searching](help:search).

## What the page shows

- **The search list**: whether it is ready, or being built; while it is built, what it has reached.
- **Changes not yet in it**: changes made since the list was last brought up to date. The background build (the site's own work behind the scenes, which keeps the list up to date) reads them every minute.
- **Pieces in it**: how many things the list holds.

## To rebuild the search list

Rebuild it if search misses something it should find. Rebuilding loses nothing: the list is only a copy.

1. Click **Access** > **Search**.
2. Click **Rebuild the search list**.

The page says **Asked for.** The background build starts over within a minute and works through the site a little each minute; on a large site that can take hours. Search keeps working meanwhile, from the list as it is. A technical helper can rebuild it at once on your host, with the command the page names (see [BFM Cron](help:cron)).

## Good to know

- The background build runs only while the site's background work runs (see [BFM Cron](help:cron)). If **Changes not yet in it** keeps growing over an hour or more, the background work has stopped: ask your technical helper to look at [BFM Cron](help:cron). If the site is set to do its background work when pages are opened (the usual way), opening a few pages may start it again.
- Search shows each person only what they may see, whatever the list holds.
