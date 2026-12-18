# A first tour of the site

This tour walks you through the site once, on its real pages. A circle shows which button to click, and a box beside it says what to do. Whatever you make is real, and at the end you choose whether to keep it.

To begin, click **Start the tour**. You can stop at any time.

There are two tours: the full tour, for anyone allowed to start {projects} (ten to fifteen minutes), and the short tour, for everyone else, which changes nothing. Under each, **Read every step** shows its steps, to read without taking the tour.

@tour example id=school label="School" top="School year" inside="Math" level="Lesson" levels="Lessons" item1="Lesson 1: Counting to 100" item2="Lesson 2: Adding" item3="Lesson 3: Taking away" comment="We did this one outside, with chalk."
@tour example id=home label="Home" top="Our house" inside="Spring cleaning" level="Job" levels="Jobs" item1="Clean out the garage" item2="Wash the windows" item3="Plant the garden" comment="We need more seed packets first."
@tour example id=work label="Work" top="Our business" inside="Newsletter" level="Task" levels="Tasks" item1="Write the first draft" item2="Choose the pictures" item3="Send it out" comment="The draft will be ready by Friday."
@tour example id=own label="My own" top="" inside="First part" level="Task" levels="Tasks" item1="First task" item2="Second task" item3="Third task" comment="This is my first note here."

## The full tour

### 1. What will you use this site for?

@tour step tour=full page=any do=ask

The tour asks one question: **School**, **Home**, **Work** or **My own**. Your answer picks the names the tour fills in for you, so the example looks like your own work. These steps use the School names. With **My own**, the tour asks what to call your first {project}.

### 2. Start your first {project}

@tour step tour=full page=projects on=new-project do=click

Each {project} keeps one piece of work together: its {items}, conversations and {=files}. On your {Projects} page, click **Start your first {project}**. If you already have some, the button is **New {project}**, in the side column.

### 3. Give it a name

@tour step tour=full page=projects.new on=project-name fill=project-name:top do=next

The tour has typed a name in **Name**, such as **{eg:top}**. Change it if you like, then click **Next** in the tour's box.

### 4. Say what the {items} inside it are called

@tour step tour=full page=projects.new on=level-1-name fill=level-1-name:level;level-1-plural:levels do=next

Under **Level names**, the tour has typed what the {items} inside this {project} will be called: **{eg:level}**, and **{eg:levels}** for more than one. You can change these later. Click **Next**.

### 5. Create it

@tour step tour=full page=projects.new on=project-create do=click

The rest of the form can stay as it is. Click **Create**. Your new {project} opens on its overview: its main page.

### 6. Start one inside it

@tour step tour=full page=project on=new-inside do=click

Any {project} can hold others inside it: a School year can hold one for each subject. In the side column, under **Inside it**, click **New {project} inside it**.

### 7. Name the one inside

@tour step tour=full page=projects.new on=project-name fill=project-name:inside do=next

The tour has typed **{eg:inside}** in **Name**. Change it if you like, then click **Next**. It takes its {item} names from the {project} it is inside.

### 8. Create the one inside

@tour step tour=full page=projects.new on=project-create do=click

Click **Create**. It opens on its own overview.

### 9. Add your first {item}

@tour step tour=full page=project on=quick-add-button fill=quick-add-title:item1 do=click

Under the list, the box that starts with **New** is for adding one quickly. The tour has typed **{eg:item1}** in it. Click **Add**.

### 10. Add another

@tour step tour=full page=project on=quick-add-button fill=quick-add-title:item2 do=click

The tour has typed **{eg:item2}**. Click **Add** again.

### 11. Add one with a due date

@tour step tour=full page=project on=with-details do=click

To give one more than a title, such as the day it is due, click **With details…** beside **Add**.

### 12. Fill in its details

@tour step tour=full page=items.new on=item-add fill=item-title:item3;item-due:+7 do=click

The tour has typed **{eg:item3}** in **Title**, and a day one week from today in **Due**. You could also write notes, or choose who does it, under **Assigned to**. Click **Add**. Once it is due, it shows on your {Projects} page under **Due for you**.

### 13. Mark one done

@tour step tour=full page=project on=item-done row=item1 do=click

Tick the box at the start of **{eg:item1}**. A ✓ shows it is done, and it moves out of the list until you click **Show done**. A box you cannot tick is one your role does not let you mark done.

### 14. Open one

@tour step tour=full page=project on=item-link row=item2 do=click

Click **{eg:item2}** to open its own page, where its details and its {comments} are kept.

### 15. Write your first {comment}

@tour step tour=full page=item on=comment-add fill=comment-box:comment do=click

{Comments} are the conversation under each {item}. The tour has typed one in **New {comment}**: change it if you like. Click **Add {comment}**.

### 16. Invite someone

@tour step tour=full page=any on=top-access do=click skip=20

To bring someone else in, such as a child, a helper or a co-worker, click **Access** in the top bar. To skip this part, click **Skip** in the tour's box. (Steps 16 to 19 are part of the tour only for someone who may manage people: the Owner, and Admin unless your site changed it. For anyone else the tour goes on to Help.)

### 17. Open People

@tour step tour=full page=admin on=access-people do=click skip=20

In the menu down the left side, click **People**.

### 18. Add a person

@tour step tour=full page=admin.people on=add-person do=click skip=20

Click **Add a person**.

### 19. Fill in who they are, and send it

@tour step tour=full page=admin.people.new on=person-add do=click skip=20

Type their **Name**, and their **Contact address**: the email address their invitation goes to. Leave **Send them an invitation** chosen, so they choose their own password. (If it cannot be chosen, mail is not set up on this site yet: type a starting password for them instead.) Under **Add to {projects}**, tick the {project} you made. Then click **Add** at the foot of the form to send it, or **Skip** in the tour's box to send nothing. For a young child with no email, see [People](help:people).

### 20. Help is always here

@tour step tour=full page=any on=help-link do=next

Every page has **Help** in the top bar. It opens the part of this guide about the page you are on. Click **Next**.

### 21. Keep it, or clear it away

@tour step tour=full page=any do=finish

That is the whole loop: one {project} with another inside it, {items} added and one marked done, and your first {comment}. Choose **Keep it** to go on working in what you made, or **Move it to the bin** to clear it away: the first {project} you made opens on its Delete page, which lists everything inside it, and its **Move to the bin** button moves it all. Something in the bin can be brought back for a while (see [Deleting, and deleting for good](help:delete)).

## The short tour

This tour is for anyone who works in {projects} that someone else started. It points at each button and says what it does, but changes nothing: you click **Next** to go on.

### 1. What is due for you

@tour step tour=short page=projects on=due-list do=next

Your {Projects} page opens after you log in. At the top, **Due for you** lists {items} given to you that have a due day, the late ones first. Click **Next**.

### 2. Open one of your {projects}

@tour step tour=short page=projects on=project-link row=first do=click

Under **All {projects}** are the {projects} you are in. Click the name of one to open it. If none is listed yet, ask whoever gave you your login to add you to one.

### 3. Marking one done

@tour step tour=short page=project on=item-done row=first do=next

When you finish one of your {items}, tick the box at the start of its line. A ✓ shows it is done. A box you cannot tick is one your role does not let you mark done. The tour does not tick it for you: click **Next**.

### 4. Open one

@tour step tour=short page=project on=item-link row=first do=click

Click the title of one {item} to open its own page, where its details and its {comments} are kept.

### 5. Writing {comments}

@tour step tour=short page=item on=comment-box do=next

{Comments} are the conversation under each {item}. To write one, type in **New {comment}** and click **Add {comment}**. Everyone in the {project} can read it. The tour does not send one for you: click **Next**.

### 6. Help is always here

@tour step tour=short page=any on=help-link do=next

Every page has **Help** in the top bar. It opens the part of this guide about the page you are on. Click **Next**.

### 7. The end of the short tour

@tour step tour=short page=any do=finish

That is the short tour. To take it again, open **Help** and choose **A first tour of the site**.
