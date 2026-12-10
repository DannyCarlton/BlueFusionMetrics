# Importing questions

Questions you already have can be brought into a quiz from a {=file} on your computer, instead of being typed one by one. You see everything that was read before anything is saved, and then it is saved all at once or not at all.

## What it reads

The easiest is a CSV {=file}: a table saved as plain text, which any spreadsheet program can make.

1. In a spreadsheet (Excel, Google Sheets or LibreOffice), type these five words in the first row, one in each column: question, right, wrong, wrong, wrong.
2. Below, one question a row: the question in the first column, the right answer in the second, and three wrong answers in the other three.
3. Save it as CSV. In Excel, choose **Save As** (in the first menu, at the top left), then **CSV (Comma delimited)**. In Google Sheets, open the first menu at the top left and choose **Download**, then **Comma-separated values**.

Opened as text, its first two lines look like this:

> question,right,wrong,wrong,wrong
> What is 7 + 5?,12,11,13,75

The right answer is always the second column: pupils see the choices shuffled.

If you already use one of these, it reads their {files} too:

- **Your quiz JSON** (a {=file} written for this site's quizzes): a title and a list of questions, each with its question, four options and the number of the right one, counting from 0.
- **A QuizJS pair list**: a CSV whose first line is a question with ... in it, its second line two column titles, then one pair a line. For example: What is the capital of ...?, then Country,Capital, then France,Paris. Each pair becomes a question ("What is the capital of France?", right answer Paris); its three wrong choices are drawn from the other lines' answers, and marked "drawn" so you can look them over.
- **Moodle GIFT or Moodle XML** (questions saved from Moodle, a program many schools use): multiple-choice questions. Formatting becomes plain text, a question with a picture is left out (and listed), and feedback is not kept. When the {=file} sorts its questions into categories, you choose which come in.

## To import questions

1. On the **Teach** tab, click the lesson's title, then its quiz.
2. Click **Import questions**.
3. In **What to import**, choose the {=file}.
4. Click **Read it**. Nothing is saved yet.
5. Read **What was read**: how many questions can come in, those that cannot (each with the reason), and the writing checks for the questions coming in and for the whole quiz after. Open **The questions that would come in** to read each one with its choices.
6. If the {=file} has categories, tick the ones you want and click **Look again with these categories**.
7. Click **Import** (it says how many questions, such as **Import 12 questions**).

The page then says how many questions and choices were saved, and their numbers in the quiz. Click **Back to the quiz**.

## Importing the same {=file} again

When a {=file} was imported into this quiz before, the page says when, by whom and how many questions. Importing it again adds its questions a second time: tick **Import it again** before clicking **Import**.

## Good to know

- Each question needs exactly four choices, one of them right; any other is listed and not brought in. A question's text is at most 500 characters, and a choice's too.
- At most 140 questions at a time, and a {=file} of at most 5 MB (or the site's largest upload, set on **Access** > **{Files}**, when that is smaller). With more, split them: put at most 140 rows in each CSV {=file}, or untick some categories, and bring the rest in next time.
- New questions go after those the quiz already holds, in the order they come.
- Once the import is saved, the site no longer keeps your {=file}; one read and never imported is removed later.
- Importing needs the Teach permission.
