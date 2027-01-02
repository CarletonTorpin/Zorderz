# Changelog

All notable changes to Zorderz are recorded here. The format follows
[Keep a Changelog](https://keepachangelog.com/), and versions follow
[Semantic Versioning](https://semver.org/). Newest first.

Zorderz ships as two artifacts that upgrade together: the theme
(`zorderz-theme-<version>.zip`, the platform kernel and Core services) and the
apps bundle (`zorderz-apps-<version>.zip`). **Install or upgrade the theme first,
then the apps**: the ordering matters and is not enforced by WordPress. From 2.0
there is a third, optional download: the reference Charts hub
(`zorderz-hub-<version>.zip`), a Python service for a separate computer. From 2.2
there is a fourth, optional too: the gateways (`zorderz-gateway-<version>.zip`),
small services a business runs in its own Cloudflare account.

---

## [Unreleased]

## [2.6.0] - 2027-01-02

A whole working day for somebody who works alone ("Just me"). A customer calls and is booked, **Start** and **Finish** lead to the next
step, and whoever has not answered or paid is named. Each question comes at the moment it is useful, with its reason, and nothing has to
be filled in ahead. What they set up goes along in one file, out of a copy they only tried and into their own site. A team's screens stay
as they are; what is new for everybody is that each press is heard, also on a slow line. No table changes. Install the theme first, then
the apps; the Charts hub changed only in its number.

### Added

For one person ("Just me"):

- **Book a visit**, beside **New estimate** on home. Type a name, or paste the customer's whole message, a letter, a form from a website, or
  a voice mail that the phone wrote down: the number, the address, and what it is about go where they belong. Customers they know come up
  after two letters. A time that is taken, a day off, and time they kept for themselves are asked about first. Then **Tell Riley?** opens Messages with the day, the time, and the address in it. "Gate code 4821"
  is kept locked with the visit, and **Show gate code** on the job has it when they stand in front of the gate.
- **Another day, or not at all.** **Change** on a visit shows all of it: who, when, how long, the phone number, the address, and what it is
  about. What is put right there is right on the estimate, the invoice, and the calendar too, and the other way round. Where the time
  changed, the customer can be told. A visit that is cancelled leaves the calendar, and the words for the customer are ready.
- **Told by email** where there is no number to text: the day, another day, and a visit that is off.
- **Stop for today**, for work that takes more than one day. The hours stop, **When do you go on?** books the next day, and the customer
  reads "I will be back on Tuesday, January 5 at 9:00 am."
- **"What comes next?"** when a visit is finished: **Write the estimate**, **Make the invoice**, **Book another visit**, or **Nothing
  more**. The customer and the work go along. Work from an estimate goes on to its invoice, and **Add something first** is for what was done
  beside it. Whoever is called away right then finds the question on home.
- **Nothing that was begun is lost.** An estimate or an invoice that was read and not saved stands on home (*You began an estimate for Riley
  Reed*) and opens where they left it, with its customer, also when the phone loaded the page again in between.
- **They said yes.** One press on a sent estimate records it, asks **When do you go?**, books the day, and offers to tell the customer.
  **They said no** is one press too, and **Open it again** takes it back.
- **Who has not answered, and who has not paid.** Home names a customer who has an estimate for three days and said nothing, one whose
  invoice is past its day, and one whose invoice was made and never sent. One press opens the words, and they send them themselves.
- **Customers nobody typed in.** Everybody they wrote to or were at, with their visits, estimates, and invoices, what came in, and what is
  owed. The search on home finds them, and **Call**, **Text**, and **Directions** are a press away.
- **Hours that keep themselves.** The first **Start** asks once: *Keep track of your hours?* With a yes, **Start** and **Finish** write
  the time down, and each job knows how long it took. A forgotten **Finish** is one question, on home or behind the next **Start**: *When
  did you finish?* **The job is done** and **Not done yet** answer it for the job as well, and the hours of the jobs since then are kept.
- **An estimate said in one breath.** "Riley Reed 14 Elm St Fargo fix sink 90 replace 2 faucets 180 each half down", as somebody says it to
  a phone, becomes the customer with the address, two jobs with their prices, and a deposit. "200 for the gate and 60 for the latch", "the
  gate is 200, the latch will be 60", "fix gate 200 and 45 for parts", "3 hours at 65", "300 sq ft at 2.50", "hang 3 doors at 85",
  "2 yards of gravel 45 a yard", "labor 65 an hour, about 3 hours", "outlets 3 at 40", "tree trimming 220 flat", "two hundred dollars",
  "200 labor 50 parts", "discount 20", and "10% off" are read too. A year, a size, and how many there are stay words, and a place behind
  the price ("mount the TV 120 over the fireplace") goes with its work. "A couple of shelves 60 each", "an hour and a half at 60", "2.5k",
  and "about 200" are numbers, too. What is not sure is asked.
- **Leave out the prices.** "3 shelves, hang a door, Riley Reed 701 555 0133" is two jobs and a customer, and each line asks what it costs.
  "Labor 3 hours" asks *What does one hour cost?* The line and the total count along while the number is typed.
- **Zorderz knows their prices the next time.** What stood on an estimate is remembered, and nobody has to say it in the same words: "3 hours
  labor", "hang a door", and "fix the fence" find *Labor (per hour)*, *Hang doors*, and *Fix fence* with their prices. "Mow lawn trim hedge
  Mike" is two things and a customer. What says more than the list does, like "mow lawn and edge", is other work, and its price is asked for.
  Another price than the list has is used for this one, and *This is my price from now on* is a tick away.
- **"How many hours?"** "Labor 60 an hour" has its price, and nobody said for how many. The line asks, and **Just one** is an answer too. It
  is the same by the foot, the yard, or the window. What is free, included, or at no charge is not asked for a price.
- **Whose it is, whatever the name.** The place in the line says it, and no list has to know it: "Nguyen 14 Elm St West Fargo sink repair
  90", "3 outlets 40 each Mrs. Adeyemi 701 555 0133", "Oak Street Cafe: fix the door 120", "fix the gate 200 for Bob & Sue Miller", "Uncle
  Bob fix the gate 90". "Spring cleanup", "Rose bush trimming", and "Kohler faucet repair" are still nobody. **Book a visit** reads what a
  caller says the same way, and nothing that was said gets lost.
- **A text greets people the way their owner would:** "Hi Riley,", "Hi Mrs. Adeyemi,", "Hi Bob & Sue,", and a plain "Hi," for "The Millers"
  or "Blue house".
- **"Total 260"** at the end is what all of it comes to, and no thing of its own. Where the lines come to something else, that is said.
- **"Plus tax"** asks how much it is, once, and puts it on every estimate.
- **A deposit goes the whole way.** "Half down" or "$100 up front" stands under the total and on the estimate. Where the place of the work
  has a limit for it, the amount keeps to it by itself, and that is said. After the yes, **Record the deposit** makes the invoice and notes
  the payment on it, and at the end of the job the rest is what is asked for: **Send the invoice** or **Did they pay?**
- **Mistakes can be taken back.** **Take a payment back** for one that was noted by mistake. An estimate that was only a try takes its
  invoice, its payments, and its job along when it goes off the lists, and **Off the lists** in History has it, to put it back with all of it.
- **A receipt**, by text or by email, once an invoice is paid.
- **Days off and time for yourself.** Pick the first day and the last one, and press **Take Fri Jan 8 to Sun Jan 10 off**.
- **A note with a day comes back on that day.** "Call Pat on Tuesday" stands on home on Tuesday, and **Done** ends it.
- **Your business so far**, a line under the apps: what came in, how many customers, and how many prices. Each payment says what it makes
  in all.
- **Take it with you.** Name, logo, address, prices, ways to pay, tax, and clock in one file. **Bring in a setup file** under Settings, or
  **I have a Zorderz file** under the first question, shows what is in it before anything changes. Customers, estimates, photos, and
  anything that opens a door stay out of it.

For everybody:

- **Every press is heard.** A button that has to wait for its answer is dimmed until the answer is there. The second of two quick presses
  does not press what has only just come up under the finger, and the same question never opens twice.
- **A number copied from a phone's contacts** comes with marks that nobody sees, and was no number to any app. They go as it is pasted.

### Changed

For one person ("Just me"):

- Home shows the visits after the next one in a line each, the three most pressing things, and how many more there are. The corner button
  that opens Settings says so, with the business's letters or logo in it once there are any.
- Jobs has **To do**, **Later**, and **Done**, and **Start** is the first button of a visit. Estimates has **Open**, **New**, **Invoices**,
  and **History**, where **Said yes** and **Said no** are a press away. One that did not go out says **Send it**.
- Before an estimate is saved, the customer stands on one line, so the work and the total are on the same screen. A small number at the end
  ("new bulb 8") is the price with one tap. An empty list has the button that fills it.
- **Save and send it** has the text or the email there sooner: what was just looked at is not loaded a second time. And the words for the
  customer come with the booking itself.
- An invoice in the list opens where a payment is written down, and not as a picture of the paper. One that is paid says **Paid**.
- An opened estimate says for when its work is booked, that it has begun, or that it is done. **Make the invoice** stands out once the work
  is done, and not before.
- An estimate that is sent once more some days later asks whether they had a chance to look at it, and a late invoice is a friendly reminder.
- "At" is the price of each one: "hang 3 doors at 85" is three of them, and that is told. It was one price for all three. "For" is for all
  of them, as before.
- What is counted by a measure reads as it was said, on the job and in a text: "Labor (3 hours)", "Paint fence (300 sq ft)".
- Hints are there only where something is in doubt. "The number at the end is read as the price" stood under nearly every estimate.
- **An invoice says what its estimate says until it is paid.** One more line, another price, or the customer's right name used to change the
  estimate alone, and the invoice kept the old amount. One that is paid keeps what was paid.
- A press on a visit in the Schedule opens its job. Month is a plain month, with dots on a phone.
- A photo taken while a job is running goes to that job.
- Notes, Hours, Media, a job's own page, and Settings ask nothing that only an office needs, and **Add apps** says in plain words what each
  app is for, the most useful first.
- The first time a text or an estimate goes out, the question is who it is from, with the reason that fits the moment. Their first name is
  asked for there too, and Zorderz greets them by it at once.

### Fixed

- **The first start on a slow line, for everybody:** "Something went wrong loading the app" came up while its files were still on their way,
  and stayed there when it had long started. It says "Still loading" now. The message is there for a start that really failed.
- **An opened estimate, for everybody:** after each answer it fell back to "Loading" and lost its place. It stays where it is now while it is
  read again.
- **Schedule, for everybody:** on January 1, Month opened on December. It opens on the month it is today.
- **Gate codes, for everybody:** a phone number beside the word "gate" was taken for its code and hidden, and so were an amount in euros,
  pounds, yen, or rupees, and a ZIP code ("Fargo ND 58102 gate won't close"). A code stays hidden as before.
- **New estimate, for everybody:** "Riley Reed <riley@example.com>", as a mail program writes it, lost its address when it was pasted.
- **The file with a company's data, for everybody:** a value locked with the site's own key could stay in it where many slashes stood close
  together, about 1 time in 300 for a value inside other data. Nobody else can open such a value. It is left out now, like the others.
- For one person, **an estimate that was typed without prices lost its words.** "3 shelves" became the customer's address, and in "fix fence,
  Riley Reed, 701 555 0133" Riley Reed became a town. Each thing is a line now, and the customer stands in the boxes.
- For one person, "install 22 shelves" cost $22, "delivery 30 miles" was for somebody called Miles, "hooks (10)" was one hook, and "2. hang a
  door" in a list was two doors.
- For one person, a price that was remembered for "Door" was put on "paint door frame", and the rest of the words was gone.
- For one person, **a price beside a gate was taken for its code.** "Back gate 200", "gate 200, latch 60", and "200 for the gate" lost their
  price, and the customer could read "[gate code sealed]". They are prices now, where the number looks like one and nobody speaks of a code.
  A code that is typed with an estimate is locked away as before. It is no line of it any more, and the job that comes of it can show it.
  Where a site cannot lock a code away, it tells you to write it down.
- For one person, **a text left out what came off.** The lines of an estimate or an invoice with a discount did not add up to its total.
- For one person, a price in the middle of the words ("fix the sink 90 in the kitchen") was asked for, and a price right before a phone number
  ("fix sink 400 701 555 0133") was lost. "Labor $65/hr, 3 hrs" came to one hour.
- For one person, **Save without that line** stayed under the buttons when the line had its price by then, and would have taken it off.
- For one person, a booked job counted as "waiting for a yes" where nobody had pressed **Mark accepted**, a cancelled visit stayed on the
  calendar, an invoice that had not gone out said **Sent** in the list, and the customer's own copy could say who had changed it.

## [2.5.1] - 2027-01-01

A customer's message, read whole. For one person ("Just me") without a billing system; a team reads as before. No table changes.
Install the theme first, then the apps; the Charts hub changed only in its number.

### Added

- **Each job in a message is a line of its own.** "Could you fix the gate? Also the fence needs painting." made one line, and the
  second job was gone. Lists with dashes or numbers are read the same way, in the order they were written.
- **What a contact form sends** ("Name: ... Phone: ... Address: ... Message: ...") fills in the customer.
- **More ways people ask:** "Could I get a quote to ...", "Need someone to ...", "I was wondering if you could ...", "Do you fix
  ...?", "hey its riley can u ...".
- **What names no work is told:** *Also in the message: "It won't close anymore."*

### Fixed

- **The address in a message was left out without a word.** "We are at 14 Elm St, Fargo", "the house is at 45 Pine Road in Fargo",
  or an address on lines of its own goes to the customer now.
- **A town became an item:** "fix the gate at 14 Elm St, Fargo, $200" had a line "Fargo" at $200. So did "ND 58102".
- A name signed at the end, before or after a phone number, was left out.
- "install TV 150", "mow lawn 45 every week", and "fix gate 200 mike" lost their price. A postal code or a house number in words about
  a gate or a door could be taken for one.
- A name in a message keeps its capital letters.

## [2.5.0] - 2027-01-01

For somebody who works alone and wants one thing: type an estimate, send it, and get on with the day. And each estimate leaves the
next one with less to type. A team's screens stay as they are. No table changes. Install the theme first, then the apps; the Charts
hub, if you run one, when it suits you.

### Added

For one person ("Just me"):

- **An estimate goes out by text.** A customer with a phone number and no email address was the end of the road. **Text it** puts the
  words together, with the lines and the total. Messages opens with them on the phone in their hand, and they press send there.
  Zorderz sends no text itself: it asks "Did your text go?" when they come back, and notes it as sent when they say so. Where the
  phone can, **Share the PDF** hands the paper to another app. An invoice goes the same way with **Text the invoice**.
- **"Where should it go?"** takes an email address or a mobile number.
- **What they do most is a tap.** New estimate offers it with its price, from the estimates they already wrote.
- **Customers they wrote to before come up after two letters** of a name, or a few digits of a number. A tap fills in the rest. Their
  very number or address fills it in at once, which is said and can be undone. An address that was given for the job counts too, and
  a town brings its state.
- **A tax typed on an estimate ("tax 8%") can stand on every estimate** with one press.
- **One small question after something went well**, one a day at the most: the logo, the address, or how customers pay. "Not now" rests
  it for two weeks. After a payment in a way that is not on the papers yet, the app offers to put it there.
- **A price of the list that was changed on an estimate** can be made the usual one. It is not, unless they say so.
- **A new job starts with the hour and the length** their last ones had.
- **"It is included"** beside a line without a price, when the others have one.

### Changed

- **Whatever is typed comes to something to look at**, for one person on a site without an Ai. "fix fence 200", "200 dollars", a
  price on a line of its own, ten digits in a row, "for Riley at 14 Elm St", and a customer's own message, pasted in, are read. What
  was taken for the price is said. A line without a price asks for it where it stands, where the whole estimate was refused before.
- **One press in place of three.** "Save and send it" goes on to the email or the text, which is shown before it goes, and "Save for
  later" stands beside it. Both stay in reach at the foot of the screen.
- **On an opened estimate the next step stands alone.** Print, the sale form, and the paper signing are under "Print and more", and
  "Make it a job" stands back until the customer said yes.
- **What was read and left lying stays out of the way.** The newest stands above the box, the rest is a press away, and what became
  an estimate since is not shown.
- **The phone number stands beside the email address** on New estimate, and the address is a press away.
- **"Record a payment" starts with the way the last one came in.**

### Fixed

- **"fix the gate 200" lost its price**, for one person on a site without an Ai: the number was taken for the code of a gate and
  sealed. Behind work that is done on it, it is a price now. A code stays sealed, and so does every number a team types there.
- **Home greeted people by the name of their login** ("Good evening, admin") where nobody had typed another one.

## [2.4.3] - 2027-01-01

Repairs from a walk through the whole app as somebody who signs up alone, from the first tap to a paid invoice. No table changes.
Install the theme first, then the apps; the Charts hub, if you run one, when it suits you.

### Fixed

- **An invoice and an estimate told the customer who had pressed "Mark accepted"** ("Accepted for the customer, recorded by ...").
  It is kept in the business's own notes and stays off the customer's papers, unless the business wrote its own words for that line.
- **"Cancel" on a job's card cancelled the job at once.** It says "Cancel the job" now, and the second press does it.

Where an estimate is typed on a site without an Ai connection:

- **A number after the first word, or behind the thing, was not counted**, and the total was too low: "hang 2 shelves $45 each" came
  to $45, and "hooks (3) $5" to $5. They are 2 and 3 now, and the screen says how it read them.
- **One price for two things was taken without a word.** "TV mount and 2 shelves $240" is not guessed at any more: the screen asks for
  a price after each, or for "total" behind the price when it is for all of it.
- **Two things joined by "and", each with its price, were refused.** "TV mount $150 and 2 shelves $45" is two items now, and so are
  things with "plus", "with", "+", or "&" between them.
- **What cannot be read says why.** "Faucet 180" shows how to type it with its money sign, where "Not in your price list." stood.
  A business without a price list is not sent to one any more.

### Changed

- **New estimate** shows how to type one ("Like this: TV mount $150, 2 shelves $45, Pat Example, pat@example.com", in the business's
  own money) where there is no Ai. What cannot work there is not offered: photos without an Ai, and "Find a customer" without a
  billing system.
- **"Me and a team" has a first step.** The day stands at the top of home, above every app, with "New estimate", and the clock comes
  from the device where the site has none. A day somebody took off stays off.
- **A job's day is set where it is missing.** "1 job has no time yet" on home, and "Set the day" under My next for somebody who works
  alone, open that job with the box for its time, filled with the next hour of a working day.
- **From the work to the money, one press leads to the next.** A visit that was started has "Finish" on home. A finished job has
  "Make the invoice", and for somebody who works alone it stays under Present until it has one. What is pressed under "Where it
  stands" is answered there, beside what comes next. "1 estimate is not sent yet" and "1 finished job has no invoice yet" open that
  estimate at the very question.
- **Before the first invoice the app asks how customers pay, and when it is due**, on a site that began with "Who is this for?". Both
  can be passed by. They stand on the invoice and in its email, and under Your business, How customers pay you.
- **For somebody who works alone** a finished job says nothing about a missing photo, an unverified location, or who closed it, and
  no location is asked for where no photo is needed. "Open the job" on an estimate opens its job, and "Open invoice" the invoice
  itself.

### Versions
Theme and apps bundle 2.4.3, Charts hub 2.4.3 (nothing in it changed but the number). The gateways are those of 2.2.0: documents
gateway 1.1.0, media gateway 1.0.0. Estimates 1.33.0, Jobs 1.26.0; the other apps keep their version numbers.

## [2.4.2] - 2027-01-01

One repair: an estimate can be typed on one line, customer and all. No table changes. Install the theme first, then the apps; the
Charts hub, if you run one, when it suits you.

### Fixed

- **Items and the customer on one line lost the items**, on a site without an Ai connection. "TV mount $150, 2 shelves $45, Avery
  Example, avery@example.com" was answered with "Your price list is empty", because a line with an email address, a phone number, or
  an address on it was read as the customer's from end to end. What has a price on such a line is an item now, and so is what the
  price list knows, when it has a count or stands beside a name. The rest is the customer's: the name, the email address, the phone
  number, the address. It works in any order, also without a comma before the email address or the phone number. A word that is
  neither stands under what was left out, as before.

### Changed

- **A customer's name needs no email address beside it.** "2 shelves $45, Avery Example", or "for Avery Example" behind the last
  price, fills in the customer, and the screen says "Read as the customer: Avery Example. If it is work, type a price after it."
  Only two or more words with capital letters count as a name, only when no other customer is named, and never where two names
  could be meant.

### Versions
Theme and apps bundle 2.4.2, Charts hub 2.4.2 (nothing in it changed but the number). The gateways are those of 2.2.0: documents
gateway 1.1.0, media gateway 1.0.0. Estimates 1.32.2; the other apps keep their version numbers.

## [2.4.1] - 2026-12-31

Repairs from the first evening with 2.4.0 on an iPhone. No table changes. Install the theme first, then the apps; the Charts hub, if
you run one, when it suits you.

### Fixed

- **Date and time fields on an iPhone and an iPad** ran out of their sheet, or over the field beside them ("Make it a job": Day and
  Time). Safari puts the padding outside such a field while it draws it its own way. All of them, in every app, keep to their column
  now. A day nobody has chosen says "Choose a day" there, where an empty box stood.
- **An estimate that was saved without a name could not be emailed.** Typing the customer's email address was refused with "The
  customer needs a name, or a company.", and there was no place for a name. An email address alone is enough now. A customer without
  a name can be given one in the same box, and does not have to; it goes on an invoice that has none too. Whoever has a name still
  keeps one.
- **A job made in the evening for the same day** was past its time the moment it was made, because the time stood at the usual
  hour of the morning. For today the next free quarter hour is offered, until a time is chosen.
- **The arrow of a list** was black on dark on an iPhone.
- **The guides for Ai agents start where the home screen starts.** `AGENTS.md` still sent an agent to walk somebody who works alone
  through the business's details and prices, and it looked for app tiles on a new home screen that asks a question first. It says
  now what 2.4.0 does: the person answers "Who is this for?", the tiles come with the answer, and after "Just me" no form comes
  before the first estimate. The install guide's short path and last checks, and the README's quick start, say the same.

### Changed

- **In single-operator mode, "Go on" stands where "Save the address" stood** when an estimate has no email address yet. It saves the
  address and brings up the email, to be read before it goes.

### Versions
Theme and apps bundle 2.4.1, Charts hub 2.4.1 (nothing in it changed but the number). The gateways are those of 2.2.0: documents
gateway 1.1.0, media gateway 1.0.0. Estimates 1.32.1, Jobs 1.25.1; the other apps keep their version numbers.

## [2.4.0] - 2026-12-31

Nothing to fill in before the first estimate. In 2.3.0 somebody who works alone was sent from the home screen to long forms in
wp-admin for the business's name, the prices, and the clock. Now all of it is on the front, one short screen at a time, asked for
when it is needed, and every screen can be passed by. No table changes. Install the theme first, then the apps; the Charts hub, if
you run one, when it suits you.

### Added

- **"Fill it all in"**: the business's name and phone, address, logo, prices, ways to pay, and clock, as six short screens in the
  app. "Go through them" takes one after the other; Skip goes past any of them; each is saved by itself. It stands on home as one
  line until everything is in or somebody takes it off, and for good under Settings → **Your business**, on a site with a team too.
  The Business Profile and the Item Engine in wp-admin keep every other setting, and both write to the same places.
- **The name is asked for when it matters**: once, before the first estimate or invoice is emailed. "Not now" holds nothing up.
- **"Remember these prices for next time"** (single-operator mode): a price typed on an estimate for something the price list does not
  have goes into the list when the estimate is saved. The next estimate finds it, one or several of it ("1 shelf" after
  "2 shelves"), by whole words. Only what a person typed is offered: never a price that the list or an Ai put there. Where an Ai reads the words, that is what is typed
  or changed in the lines afterwards. A price that is in
  the list already is not changed this way.
- **The job asks where it is**, when the estimate does not say, so that "Directions" is there on the day.

### Changed

- **"Just me" sets the clock** of the device it is pressed on, while the site has none. Until now that was a step of its own. Outside the
  United States the country of that clock comes with it, while the business has named none, so the money sign and the dates are right from
  the first estimate. A site that chose "Just me" earlier and still goes by world time gets one line about it on home.
- **The home screen of a new site**: "Who is this for?" stands alone until it is answered. After "Just me" there is "New estimate" and
  one card that says so, in place of the list of first steps.
- **New estimate in single-operator mode** asks for a name and an email. The phone and the address are one press away.
- A price typed after words that hold more than the name of a remembered item stays a line of its own ("door trim repair $80" is not a "Door").
- "Choose another" on the "Set your clock" card opens the list of time zones on the front.
- A logo with dark letters stands on white in the bottom bar when the app is dark.

### Fixed

- **"Set your clock" did nothing in some places**, among them Indiana, Louisville, India, and Ukraine. Browsers report 19 time zones by an
  older name that many servers don't have. They are taken by today's name now, in the Business Profile too.
- **An empty red dot on Team**, before the site had looked for messages the first time.
- **Three wide initials** ("MWW", which every new WordPress starts with) were cut off in the side bar on a computer.

Theme and apps bundle 2.4.0, Charts hub 2.4.0 (nothing in it changed but the number). The gateways are those of 2.2.0:
documents gateway 1.1.0, media gateway 1.0.0. Estimates 1.32.0, Jobs 1.25.0; the other apps keep their version numbers.

## [2.3.0] - 2026-12-30

For somebody who works alone. A new site asks one question, "Who is this for?", and "Just me" starts with seven apps and the
day at the top, instead of every app at once. On a site with a team nothing changes by itself. A site that is in single-operator
mode already keeps its home screen, and goes the shorter way from an estimate to a job (see "Changed"). No table changes. Install
the theme first, then the apps; the Charts hub, if you run one, when it suits you.

### Added

- **The apps on home.** A business chooses which apps stand on its home screen. The others are put away, not turned off:
  search and links still open them, and "Add apps" at the end of the tiles brings them back. The list says which apps are
  ready, which need something connected first, and which are for a team. An administrator finds it under Settings too.
- **The day at the top of home** (off as it ships): the next visit with Start, Directions, and Call, what is owed, what waits
  for a yes, what needs doing, and the first steps on a new site. Estimates, Jobs, and the Schedule fill it, so nothing has to
  be connected. While the site has no time zone, "Set your clock" is the first of those steps. Another app can say its part
  on the filter `zdz_home_day`.
- **"Who is this for?"** asked once of the administrator of a site with one person and no work on it. "Just me" sets ordinary
  settings that a setup file carries as well: the starting apps, the day, single-operator mode, and the password below. After
  a setup file that says nothing of home, it is still asked. `SetupContractTest` holds the names such a file counts on.
  Whoever hires somebody later presses "I have a team now" under "Add apps".
- **Sign in with a password** (Zorderz → Settings, off as it ships), for when the emailed code does not come. The code stays
  the first way in. A password needs 15 characters or more and is refused when it is easy to guess; "Make one for me" puts
  five random words together. After ten wrong tries this way in rests for 15 minutes where they were made, after a hundred for
  one address everywhere, and the emailed code still works. A setup file turns it on only on a new site. Never for the shared
  device or an account in Privacy View.
- **An invoice emailed and marked paid from its estimate**, on a site without a billing system. The email is shown before it
  goes, with the invoice as a PDF. A payment recorded on two devices is kept once, and an estimate that changed after its
  invoice was made says so.

### Changed

- **In single-operator mode** an estimate becomes one job, with its day, its time, and how long it takes, in one sheet;
  finishing a job closes it (from the camera's question too), recorded as one person's word, unless somebody else handed it over; one press approves an
  estimate and brings its email up; and what is only for a team is not shown (people to confirm, "Clear test jobs", the bug
  button, the tours for a team).
- **A one-person site** keeps an administrator signed in for WordPress's own two weeks, in place of three days.
- **The two emails about the Charts hub say why they come and whether there is anything to do.** "Charts hub unavailable" told
  whoever got it to check a computer, and not what a hub is, what still works, or how to end the emails. Now each names the website
  that writes, says in a sentence what the hub is, that only Charts waits, and what to do in each case: after a test, nothing, and
  how to disconnect the hub; where Charts is used, three steps; and how to get no more of them. A trial tunnel's address is
  recognized, and the email says that it ends with its window.
- **Fewer of them.** An outage is one email, as before. A hub that comes and goes now writes once a day at most, not each time it
  goes away; a trial address once in all; a hub that has never answered, after a day. The self-check's same finding comes once a
  week, not every day.
- **Charts → Settings** has a switch, "Send an email when the hub needs a look". When the hub does not answer, the page says how to
  disconnect one that was only a test, and it shows what the hub's self-check found.

### Fixed

- **Charts, another hub address:** an outage of the hub before is no longer counted as the new one's.

### Documentation

- **`docs/INSTALL-FOR-AI.md`:** setting up a business of one begins with the question on the home screen, before the first estimate.
- **`docs/HUB-FOR-AI.md`:** how to end a test, what the two emails mean, and that a new trial address can take about five minutes
  until it is found.

### Tests

- **Two more tests that could fail by chance no longer can.** One, about an estimate that was made while a reading waited, counted on
  both falling into the same second, and about one run in a hundred the clock ticked between them. The other looked at a receipt's
  approval before the browser had worked out the page's fingerprint, about one run in six on a busy computer.
- **Three tests would have failed from 1 January 2027 on, or on that day:** they had a year or that very date written into them. The
  apps were right. The tests were then run on ten dates up to February 2028, and with a clock several times as fast.
- When a test script fails, the log names the check that failed, not only the script's last lines.

### Versions
Theme and apps bundle 2.3.0, Charts hub 2.3.0 (nothing in it changed since 2.2.1 but the number). The gateways are those of 2.2.0:
documents gateway 1.1.0, media gateway 1.0.0. Estimates 1.31.0, Jobs 1.24.0, Schedule 1.14.0, Charts 1.4.0; the other apps keep
their version numbers.

## [2.2.1] - 2026-12-29

A small release. The one thing to know: on a server that runs a rare PHP setting, 2.2.0 could give a wrong answer now and then,
and this version switches that setting off for itself. The rest repairs small faults found while installing 2.2.0 from its
own guide. Nothing to set, and no table changes. Install the theme first, then the apps; the Charts hub, if you run one, when it
suits you.

### Security

- **A PHP setting that gives wrong answers is switched off for Zorderz.** PHP can compile code while it runs (its JIT). It ships
  with that off, and the usual mode ("tracing") gave no wrong answers in our tests. A server set to the other mode ("function":
  `opcache.jit=function`, `1205`, `1235`) now and then answered one visit wrongly after a restart: a count was a meaningless
  number, or text that an email hides reached the Ai. Zorderz now switches the JIT off for itself on such a server, before it
  reads any other file.
- **Tools → Zorderz Integration Health and WordPress' Site Health say so,** and what to ask the host for: `opcache.jit_buffer_size=0`
  or `opcache.jit=tracing`. That repair is the better one, because WordPress and other plugins run with the server's setting.

### Fixed

- **Signing in on a server that cannot rewrite addresses** (permalinks with `/index.php/` in them): `/wp-admin/` and other pages
  that ask for a sign-in sent the browser round in circles. They lead to the sign-in page's own address now, and so does signing out.
- **The sign-in page** offers "Use email login instead" only where a plugin brings that form. Without one it led to "Login is
  currently unavailable".
- **Business Profile:** Save says how many fields you changed, not how many the page has, and "Nothing was changed." where that is so.
- **Permissions:** Media's card and Media's full screen no longer have the same name ("Media" and "Media Library").
- **Charts hub, a new one:** it no longer warns the website three minutes after its first start that its accepted numbers were not
  found. It says so after a week, or at once where accepted numbers are gone, and names the command that accepts them.
- **Charts hub, `selfcheck --accept`:** where the business's rules cannot answer all of the test questions, it says what was
  accepted, in place of "not a clean run" followed by "OK".
- **Charts hub, `keys site`** takes a public key that begins with a dash.
- **Charts, a chart by town** says so when none of the jobs names a town that the business's pack knows.
- **Charts hub, `see learn`:** stopped halfway, it no longer begins another photo. Up to now the other helpers could still take a few.

### Documentation

- **The install guides, tried again from the start** on a managed host, on Apache, and with WP-CLI, and corrected where
  they sent somebody the wrong way. A first install now stands on one page ("The short path"), once for a shell and once
  for a browser. New in them: how signing in changes after the install; that a host's "Staging" environment can still
  report `production` to WordPress, so that the staging guard stays off; that a host's kept copy of `/wp-json/` looks
  like a failed install; the `.htaccess` file on Apache; Application Passwords only over HTTPS; and how to send a zip in
  parts.
- **Setting it up with the person** (step 8): one question, what the site is for, and then a walk from the business's name
  to a first estimate.
- **`docs/HUB-FOR-AI.md`:** the Charts hub on a Mac or a Linux computer, from nothing to the first chart.
- **`docs/SECURITY-REVIEW.md`** says where many of the ideas behind the checks come from: which part of Zorderz puts each one
  to work, since which version, and a video of IBM Technology's that explains it. The check for a bug fix that is really an
  exploit began with a video of Veritasium's. Neither channel has a part in Zorderz.

### Tests

- **Nine tests that could fail by chance no longer can.** Eight looked for a short code, or for a link, in a text that also
  carries random hashes, and sooner or later a hash spells it. One went wrong in the first minutes after midnight, UTC.
- **Two tests of the Charts hub's `see learn` no longer depend on how busy the computer is.** One of them had found the fault under
  "Fixed" above; in the other, two helpers could start the second run at the same moment.
- **The unit tests run on PHP as WordPress sites do,** without its JIT. The test computer had it on in a mode ("function") that
  gives wrong answers at random on PHP 8.2 and 8.3 (see "Security" above).

### Versions
Theme and apps bundle 2.2.1, Charts hub 2.2.1. The gateways are those of 2.2.0: documents gateway 1.1.0, media gateway 1.0.0. The
32 apps keep their own version numbers.

---

## [2.2.0] - 2026-12-28

Two new apps, **Notes** and **Lessons**, bring Zorderz to 32, and Estimates gains the **Document desk**, where a team
makes, emails, and tracks estimates and invoices on the business's own store, with or without a billing system. The
Route Planner finds places for a sign trailer, for yard signs, and for door hangers from one sentence. The Schedule
books a visit straight from a job, a lead can be emailed in words written for that one customer, Prep can check a job
against its bill, and receipts are built on your own site. Much of this stays off until an administrator turns it on.

**This release also closes faults that were open in 2.1.2**, among them a list of the team's photos that a visitor
without an account could read. "Security" below says what was open. Please update soon: install the theme first, then
the apps.

### Upgrade notes

**Do this**
- Upload both zips, the theme first, then the apps, and reload open Zorderz pages once. The next page load makes the
  new tables and columns by itself, and puts some older column definitions right once; on a large site it can take a
  moment. WordPress 6.5 and PHP 8.0 are still enough. The Charts hub and the gateways are optional and never installed
  in WordPress.
- **Open wp-admin once as an administrator after the update.** The photos, sketches, signature pages, and receipt
  pictures stored before are then made private in WordPress, in small steps over some minutes. If the early Privacy
  View gate is installed (Zorderz → Privacy View says so), the same page load tells it what this version opens. Until
  then, an account in Privacy View cannot open what is new in this version.
- **If you sent receipts from this site,** look in the web server's log for requests to `/wp-trackback.php`. Up to
  2.1.2 WordPress gave whoever counted through its numbers the private links of receipts. Links that were given out
  still open: give such a receipt a new link.
- **A file keeps its address, and your server opens it by itself for whoever has that address.** Somebody who copied
  the address of an older photo can still open that one photo. To close that, use the rule under Zorderz → Settings,
  "Who opens a stored file". It is off until you put it on your server.
- **If your invoices carry FreshBooks' own discount on the whole invoice,** read "Figures that can change" before the
  next pay run: up to 2.1.2 Commission added such a discount instead of taking it off.
- **Two clocks:** if the time zone in the Business Profile and the one in WordPress's General settings differ, some
  apps went by one and some by the other. Tools → Zorderz Integration Health says so now, and a box in the Business
  Profile makes them one.
- **Behind a proxy or CDN,** return the visitor's address on two filters: `zdz_client_ip` (customers' pages, receipts,
  Knowledge links, registration) and `zdz_magic_link_rate_limit_ip` (sign-in). Without them all visitors share one
  limit.
- **Invoices with a pay link on a FreshBooks invoice:** look at them in FreshBooks. Up to 2.1.2 the link took the
  place of the invoice's own lines.
- **New Invoice** takes the number printed on the FreshBooks invoice now, not FreshBooks' own id for it.
- **Invoices in a currency without cents, or with three decimals** (yen, won, dinars): look at the list in Invoices. A
  payment that shows "received" with another amount than its invoice was charged wrongly, and Refund stands beside it.
  Pay links not paid yet now charge what their page says.
- **Stock with "Auto-deduct from billed jobs" on:** it takes things off the shelf for the first time, starting with
  invoices dated from the day of the update, also where an invoice was paid or changed through Zorderz. Count your
  shelf once.
- **If your Identity Pack lists each role's apps**, add `zdz-notes` to the roles that should have Notes.
- **Prep:** open one job as an administrator and read "Details" above its rows. It lists the lines that were not shown
  to the Ai, because Prep did not know a word in them. Type your team's words on Prep's settings page, and the list
  gets shorter.
- **If this site was moved here with Company Data by 2.1.2 or earlier:** the receipt links customers held before the
  move are dead, and a receipt nobody approved opens to whoever has its new link. Approve it or make it again.
- **Address links:** set your country under Business Profile → Contact → Country, so that a map link names it.
- **Knowledge, Email-In:** some minutes after the update open Knowledge's settings page in wp-admin. If emails to its
  mailbox had stopped being filed, it says how many older ones from your team lie there unread, and asks: "File them"
  or "Leave them". Nothing old is filed without that word, and an old answer to a direct message never is.
- **Business Profile, senders:** alerts, surveys, messages, and documents go from the address you set for each. Until
  now they all went from the default one. If you filled them in, check that your mail service may send from them.
- **Knowledge:** the permission "Knowledge Vault Uploads" now holds however a document comes in: by the form, as
  pasted text, from the chat, or by email. Salespeople, the office, and the shop do not have it unless you gave it to
  them. If they file documents by email, give it to them first.
- **Receipts made before this version** went out with a link that does not open. Press "Fix invoice link" beside each
  in Manage Receipts, and its invoice carries one that does. If the invoice's number has letters or dashes, make the
  receipt again instead.
- **Prep, "How you cut":** look at it once after the update. The rolls you cut from and the numbers you cut by are
  settings of your own now. Prep asks when one is missing, and makes no cut plan until a roll is listed.
- **If your Ai is the model gateway** or another service without zero retention, open Zorderz → Ai usage and look at
  "What an outside Ai may be told". Products that are not in your catalog, and towns that are not among your places,
  are held back until you add them. A provider of your own that has a zero-retention contract needs `zero_retention`
  in its entry.
- **Fees you collect for somebody else** (a permit, for example): tell Commission which words such lines use, before
  the next pay run (`compensation.yml ledger_words`, or the filter `zdz_compensation_ledger_kinds`). Until then they
  earn commission like any other line.
- **Left and right on the team's copy of an estimate:** list the items that need it again in your Identity Pack
  (`rules.yml estimates.side_notes`). On estimates saved before, that line is not shown.
- **Office hours** are empty unless you typed them. Look under Zorderz → Settings.
- **A Charts hub with a region pack of your own:** update the hub and the site together, and compare the pack and
  `hub.json` with `hub/README.md`. Unknown keys are ignored. Run `python -m zorderz_hub region check` to list the
  layers the hub does not know. The first start takes longer, because the hub reads the region's layers and its
  imports once more. A saved chart that uses one of the old places says so: ask the question again and save the new
  chart.
- **Stock:** people who are not the owner or an administrator no longer see what things cost. To keep it as it was:
  Stock, Settings, "Who sees what things cost".
- **Field and shop roles get two more notices,** when a job or a project step is given to them. Turn them off under
  Zorderz, Settings, "Notices for the field and the shop".
- **Short codes that are also words on your paperwork** (EA, NA, PO): estimates that carry one now belong to the person
  who has it, older ones too. Check it once.
- **Commission: a sale with something in question waits now,** and earns nothing until somebody has looked at it. So
  after the update open the months you have not locked yet, for each person: what waits stands at the top of the
  statement, with the reason, and an administrator settles each one there or under Settings → Commission, Review. Two
  things settle many at once: where a line is work or a fee (a permit, a rush fee), say once that lines with that name
  cost you nothing, with the button under it; and give every item you sell a cost under Settings → Commission, Costs,
  0 if it has none. To have such sales paid as they are worked out, as before, choose so under Settings → Commission,
  Pay rules. More under "Figures that can change".
- **Commission: look at Settings → Commission, "Errors and omissions" once.** It finds what earlier versions may have
  counted wrong in the months you have paid already, such as a discount that was added or a sale in two months, as far
  as the app kept those calculations. Some of it can only be said with the invoice copy on (the tab "Invoice copy").
- **Commission:** drafts of open months can change; read "Figures that can change". The checkbox about card fees is
  gone: it had no effect.
- **Agreements outside the United States:** where no legal pack was ever chosen, new agreements stop until you choose
  one. Agreements that are made keep theirs.
- **Usual terms of the Document desk** now also stand on estimates made in the app. Empty the box if you do not want
  that.
- **Surveys:** look at the new settings. Tasks from call notes and the notice about late follow-ups are on.
- **Safe Mode:** a site that had the hidden option `zest_blind_pricing` on hides prices from everybody but owners and
  administrators now; it only stopped price changes before.
- **Reading every folder of the mailboxes** (off) empties the email index and reads the mailboxes again, which can take
  hours. Nothing in the mailboxes changes.
- **Copies in a person's own calendar** (off) need the permission Calendars.ReadWrite at Microsoft, or the scope
  calendar.events at Google.
- **The company's Outlook sync,** if it is on, goes on with the mailbox each person had. Open Settings → Zorderz
  Scheduler → Mailboxes once, look at the list, and press Save mailboxes. A mailbox that is somebody else's address is
  not opened any more, and people added later need theirs entered there.
- **Sealing old gate codes** changes stored notes and lines: make a backup first.

**What changes by itself**
- **Photos:** Camera and Media refuse a picture whose own details say an Ai model made it, and say why. To only record
  such pictures, choose "Only record it" under Zorderz → Photo check.
- **Notes** appears for sales, operator, shop, and field roles and for administrators; the shared device has none.
- **Schedule** opens on the Week. Calendar is now called Month, Availability is Days off, and the Team tab is gone,
  because the Week shows everyone.
- **Who sets a job's time:** whoever does a job sets its time while nobody else has. A time somebody else set they no
  longer move: they see who set it and ask for another one, and it stays until somebody in charge says yes. To let
  everybody move their own as before, choose so under Settings → Zorderz Jobs, "Who sets the time". Single-operator
  mode is as it was.
- **Media** opens on Everyone, the team's photos by the day they were taken. New photos stay private to the person who
  took them until they are shared, unless you choose otherwise ("Who sees new photos", Zorderz → Settings).
- **One road to the Ai:** Leads, Knowledge, Stock, and Dot Plot use the site's own Ai as soon as it is set up, else
  the model gateway. Calls to the gateway count in the monthly Ai budget too, and a used-up budget stops them. Type
  the gateway models' prices under Zorderz → Ai usage → Setup; until then they are counted at your primary model's
  prices. A site with no budget set works as before.
- **Prep** reads a job's notes with the site's own Ai first where that is set up. "The model gateway only", on Prep's
  settings page, keeps the reader you have.
- **Estimates:** an estimate made before a billing system was connected is sent to it when you approve it.
- **Estimates:** the lines you put on every estimate (a delivery, a closing sentence) stand on it from the start now,
  also without a billing system. One that was made before gets them when you approve it: they are named with the new
  total, and you look again. One that a customer has seen goes as it was seen.
- **Leads** asks the customer relationship manager whether a contact has the tag "Do Not Email" before it drafts or
  sends an email. Change the tag, or leave it blank, in the app's settings. A new search counts in the figures only
  once it is filed; searches from before count as they did. A search for a salesperson whose code is on nobody's
  account is not filed; a lead admin files it.
- **Visitors** who are not signed in are told nothing of the site any more: no page's name or title, feed, sitemap,
  list, or embed. If you also run your website in the same WordPress, or other programs read its posts, choose "Your
  published pages and posts" under Business Profile → Web → "Pages for visitors". Files and people stay closed there,
  too; a gallery opens them on the filter `zdz_visitors_may_see`. The sign-in page asks page caches to keep no copy.
- **Contact cards:** a customer's street address is looked up only when a geocoder is set, once per address. With
  none, nothing is sent.
- **Surveys:** customers remembered as having no email address are looked at once more, so the first batch may open
  more follow-ups than usual, never more than the batch size. Check the tag in "Do-not-survey CRM tag": it works now.
- **Chat:** answers appear while they are written, and the Ai router's quick model, if one is set, picks the figures a
  question needs. Both can be turned off under Zorderz → Chat.
- **Commission** counts every kind of line on an invoice as a sale, except money: a refund, a discount, a card fee, a
  tip, and what a business only passes on. The words for that last kind are the business's own
  (`compensation.yml ledger_words`, or the filter `zdz_compensation_ledger_kinds`).
- **Names of roles:** two roles without a name of your own have new ones, also on WordPress's Users screen: Production
  Lead (was Shop Foreman) and Field Staff (was Field Tech). The sign-in page greets with your business's name.
- **Printed estimates** use the paper of your country. The ways to pay at the top are a list of your own ("Ways to pay
  on your paper", Zorderz → Settings); a site that printed them before keeps the same ones.
- **Walks of door hangers** start at 50 houses, and their time is reckoned at 50 houses an hour, where you never saved
  other numbers. The hub plans with the same size.
- **Surveys:** a follow-up is looked at again after a week, where you never saved other hours; before, it was four or
  five days.
- **Jobs and Schedule:** the Month begins on the day set in WordPress ("Week Starts On"). Sold work without a date
  stays in the coming-work list for 60 days instead of 45. A lead of the customer relationship manager closes with the
  outcome you name in Jobs' settings.
- **Leads:** a site that already used Leads keeps its spend steps, its list of companies left out, and its territory
  field; all three are on the settings page now. On a new site, a customer's spend is compared with the other
  customers of the same search.
- **Knowledge, Email-In** files an email also when somebody has opened it in that mailbox first. Photos inside an
  email's text are filed like attached ones, and the Ai looks at them; `[private]` in the subject keeps everything in
  the email Private, `[admin]` shows it to administrators only.
- **Knowledge** reads a long document to its end, in up to 25 parts, and up to 10 pages of a scan, so a long document
  uses more Ai than before. The filters `zkv_summary_max_chars` and `zkv_vision_max_pages` set the limits.
- **Receipts** offers photos of the last 180 days, and takes photos more than 100 meters apart for two places.
- **Names, addresses, and codes** are hidden a little more often: a number beside a color, for example, and a word of
  your trade inside a firm's name, unless your Identity Pack lists the word as an ordinary one.
- **Charts hub:** the nightly check skips the days you list as closed (`rules.yml closed_days`), weather is loaded
  from the date of your first invoice, and streets are ranked with equal weights until you set your own.

- **During an update,** one request does the work, and everybody else sees "Zorderz is being updated" for a moment.
  wp-admin says so when only one of the two zips was uploaded. Upload the theme first, or the apps first: beside a
  theme that is too old for them the apps wait. You can still sign in and upload the theme, a customer who opens a
  link is told to try again in a few minutes, and no background work is lost. **Beside another theme** the apps wait
  in the same way until Zorderz is active again; before, the home page stopped with an error for everybody who was
  signed in.
- **People follow their role:** a new role brings its apps and takes the old role's away. What was given or denied by
  hand stays.
- **Inbox** goes through each mailbox once more, because some emails were passed over before (see "Fixed"). Mail you
  left out or removed stays out.
- **Stock:** "low" works for the first time since 2.0.0, for every item somebody has counted, so alerts can appear.

**Off until an administrator turns it on**
- In Estimates: the Document desk, where open estimates stand, notes on a changed estimate, changes made in the
  billing system itself, and leads in the customer relationship manager (one switch for the desk's estimates, one for
  the app's own).
- In the Route Planner: letting the Ai read each place's rules, one switch for trailers and one for yard signs. In
  Jobs: asking whether the work is finished.
- In Prep: checking each job against its bill. Only managers can send an order from the shop until you name people. In
  Commission: the copy of the billing system's invoices, reading priced lines with care, pay by the more careful
  count, and an invoice without a code as the sale of whoever its estimate names.
- In Jobs: the stage of a job's lead in the CRM, amounts on an opened job, and keeping test projects out of the lists.
  In the chat: a second look at answers by a quick model.
- The sealed history of the billing system, sending an estimate again that was made in the billing system itself, and
  going on with estimates while the billing system does not answer.
- In Media: 3D uploads and the photo reader. In Notes: whether the hub may read a photographed note.
- For Privacy View: every app's switch (Media, Notes, Schedule, Receipts, Team Roles, Leads, Prep, Jobs, the Route
  Planner, and test estimates are new), "Aggregate figures", the second reader, and requiring a passkey.
- On the Charts hub: every new part.

**Before you use them**
- **The Document desk** needs the documents gateway and three values on Zorderz → Credentials. Keep a copy of the
  sealing key off the site: without it the stored documents can never be read again. If the site's salts change, type
  the desk's two keys again. Permalinks must not be Plain. If a page cache serves your site, exclude `/estimate/*` and
  `/invoice/*` from it.
- **The sealed history** needs version 1.1.0 of the documents gateway with a second database (`gateway/README.md`),
  and the check code of your own copy of the sealing key (`make_keys.py check-code`). For invoices, Commission's copy
  has to be kept; "Keep it, compare only" is enough.
- **Mailbox Identity:** look through "Backup sign-in addresses" on your people's profiles once. An earlier version could
  copy an address of a mailbox there, and whoever reads that mailbox can then sign in as that person.
- **Trailers and yard signs:** name your places under Zorderz → Route Planner first. A spot is offered only where the
  place's rules are known, read by the Ai or written in by you. Reading needs a model that can search the web and a
  monthly Ai budget. It is a reading, not legal advice.
- **Schools:** near-school searches skip the holidays only when days without school are set in Doorhangers.
- **A passkey** needs https and PHP's OpenSSL extension, and works only at the address it was added at. After moving a
  site, turn the requirement off, add the passkey again, and turn it back on. There are no recovery codes: an
  administrator removes a lost passkey and adds another.
- **Doorhangers with a regional map:** say what its road codes mean (`road_kinds`, Zorderz → Doorhangers), or no road
  counts as large or private.
- **Uploaded invoices in Receipts:** if the Ai's documents role uses another provider than your primary model, tick
  "Use whichever Ai provider is set for documents" in the Receipts settings.
- **Moving a site with Company Data:** the page says what stays behind and why. Among it are every key and connection,
  notes kept for "Just you", people's mail, passkeys, test records, the Document desk's switch, and what is open in
  Privacy View. Files made by 2.1.2 can still be read in, but they lack the jobs and the receipts' links; if the other
  site still runs, update it and make a new file.
- **The Charts hub** of an earlier release keeps working. Update it to use the new parts, then turn on the ones you
  want in its settings file. If you do not write amounts as "$1,234.50", copy the two lines that Charts' settings show
  you.

### Figures that can change
- **Commission: items marked not commissionable earn nothing.** They were paid like any other line. A cost that goes by
  a size now counts where the line names the size; it was 0 without a word. Both change open months only: a locked
  month keeps its figure.
- **Commission: work done again on something** ("Rekey 3 locks") counts as before on a site that is already running,
  and so does a Charts hub. A new site sends it to a person, as it does "Repair", until the business lists such work
  that it sells ("Reading invoices", below).
- **An item counts by the number that stands with it** in two more cases, everywhere pieces are counted: a service of
  your catalog ("Lamp rewiring 4 lamps on site"), and an item with its unit ("Glass panel 5 panels for the shop"). At
  quantity 1 both counted 1. An item that is no service waits for a person on the line of a service call. Piece-rate
  pay and the cost in Commission follow.
- **A price in brackets is money:** "Table lamp (240)" at 240.00 was read as 240 pieces, in pay by the piece, the
  tiles, and Charts. It is one lamp now.
- **Commission for more than one month** is the sum of its months: a locked month is in it as it was paid, and tiers
  begin again on the first of each. Before, the whole period went through the tiers once, without what was locked. Base
  pay is only given for days inside one month.
- **A salesperson's code that is also a word** (EA, NA, PO): estimates and invoices that carry it count for that person
  in Estimates, in the chat, and on the home tiles, older ones too. Of a sale two people share, the other one's part
  gets smaller. Pay does not change, because Commission read such codes already.
- **My next and the home tiles** count sold work without a job, invoices to send, and payments to wait for. "Jobs
  installed this month" also counts projects somebody marked installed.
- **Projects:** estimates of one customer at one house share a card, so a list can show fewer cards.
- **Estimates: what is open.** Sent estimates wait in Open for an answer, so the list can be longer. Each estimate
  counts once, with the price it has now, wherever it was changed. Those the billing system has as accepted, invoiced,
  deleted, or archived are no longer on it, and one the billing system never took stands apart, in no figure; the line
  under the figure says what is left out. One counts as accepted on the day its agreement is signed, not when its
  invoice is made. Without a billing system nothing leaves the list.
- **Records:** "most estimates in a month" counts estimates, not how often one was saved. A record that stands already
  stays.
- **What this site itself changes in the billing system** (an invoice edited here, a payment recorded at the Document
  desk) reaches the chat's sales figures, the home tiles, Charts, and Commission's copy with the next hourly reading.
  They kept the older amount, because the billing system does not mark such a change.
- **Invoices:** "Refunded" of an invoice that was paid twice is what went back of the payment it is paid by, not of
  both. An old invoice whose one payment was smaller than asked reads "paid, please check".
- **The payments of an estimate from another program** come to what its paper says, with the discount, the tax, and the
  shipping it came with. They were worked out from its lines alone. If its payments change, approve it once more before
  you send it. A tax with three decimals (8.875) is read whole on the sale form and in a payment schedule.
- **Surveys:** "Great work, no problems" is satisfied, and "Great, but the door is stuck" is a follow-up; both were read
  the other way round. The call list gets shorter by customers whose lead was closed, reviews recorded by hand count,
  and a batch takes customers of different salespeople, towns, and kinds of work when more have paid than fit.
- **Prep's tile** counts every open job, not only the 25 newest, and leaves out jobs that are cut. A job is cut in the
  color its invoice names, so the feet of each color can change.
- **A business abroad that named no currency** sees the sign of its own country's money.
- **The Ai's month** begins at your business's midnight, not at the server's.
- **Commission on an invoice with a discount goes down.** FreshBooks sends a discount on the whole invoice as an
  amount below zero, and Commission took that away from what was billed, so the discount was added. With 1,000.00
  billed and 100.00 off, 10% was paid on 1,100.00; now it is paid on 900.00. Only open months change; a locked month
  keeps its figure. A discount written as a line of its own was always right. The tax shown on such an invoice in
  Commission, Charts, the chat, and Estimates is right now, too.
- **Commission:** "60 x 35 cm" on a line is centimeters for both numbers; the first was read as inches, so a cost by
  the size falls.
- **Days, months, and years turn at your business's midnight.** Estimates, surveys, leads, goals, personal records,
  Project numbers, receipts of the month, and the invoice CSV went by the server's clock in places. An estimate made
  in the evening could carry tomorrow's date, on the customer's paper too. Records made before keep their date.
- **Hours:** "Everyone" and the accountant's files hold the hours of people who have left or no longer have Hours.
  They were missing.
- **Stock:** "Low Stock" rises from zero to the counted items at or under their level.
- **Leads:** a search for one salesperson finds leads where no service area is set. It found none.
- **Charts:** a question that names a product counts that product, "since May" and "3/10/2025" are read as written,
  "last month" goes by today and not by the last invoice, and a saved or pinned chart of a period that is still
  running goes on with new invoices. Charts' own copy of an invoice takes its discount off.
- **Chat:** two equal lines on one invoice are both listed. One of them was lost, with its amount.
- **Commission: more lines are sales.** A product line whose text only held "tip", "credit", "refund", or "reduction"
  inside a longer word was read as a tip or a discount, and nobody was paid for it. It is a sale again. Where such a
  line was read as a discount, its cost now comes off as well, so a figure can also go down.
- **Pieces sold are counted by one rule** in Commission, piece-rate pay, the chat, the home tiles, and Charts: returns
  come off, options left at quantity 0 and lines that only describe the work are left out, and fractions are kept.
  Piece-rate pay can go up or down.
- **A number written in a line's words is read,** in Commission, piece-rate pay, the chat, the home tiles, and Charts:
  "6 x table lamps", "set of 3 lamps", or "7 table lamps, installed" at quantity 1 count 6, 3, and 7. A heading at no
  price that says 17 above one priced line is 17, once. "2 floor lamps, 3 desk lamps" on one line are two items where
  your catalog knows both. Sizes and dates are never counts. Piece-rate pay goes up where more pieces are read;
  commission can go down, because each piece's cost comes off.
- **A line that may not be a sale waits for a person** and counts nothing until then: a part of a bill ("50% deposit",
  "balance due", "payment 1 of 2"), a delivery, a repair, a removal, an installation that does not say it supplies the
  items or that stands beside the line that sells them, and a line that can be read two ways. It stands on the pay
  card, in the commission answer, and in Charts' notes. Look at that list after the first month.
- **An invoice collected from a saved card counts as paid** in every app and in the hub.
- **Price rounding,** where you turned it on: the screen shows each price and the total as they will be made, before
  you save. When one line changes, the others keep their price to the cent. An older estimate is approved at the price
  on the screen. Until now the billing system got rounded prices, and nothing said so.
- **A week in the chat** is compared with the same weekdays of the year before, not the same dates, and begins on the
  day under "Week starts on" in WordPress.
- **Locked months of commission do not change.** Piece-rate pay has no lock: a past month opened again shows today's
  rule, not what was paid.
- **Commission: a period too long to read whole is an error, not a short count.** Up to 2.1.2 only the newest 5,000
  invoices of a period were counted, without a word. Now up to 20,000 are read, and a longer period says so. When the
  billing system does not answer, unit counts, the pay card, coverage, and the material report say so instead of
  showing a zero.
- **Commission: what is in question is not paid by itself.** Up to 2.1.2 the statement listed what to look at and paid
  the sale all the same, or paid it without a word. Now such a sale is in no figure, in no tier, and in no locked
  month until the question is gone or an administrator has decided: paid as it was worked out, or nothing on it. It
  waits when a line matches nothing in your catalog and you have not said that it costs you nothing, when a cost is
  not known or is higher than the price, when the words of a line and its quantity say two numbers, when the price
  book could only guess, when an item came back or was given at no price, when a refund names an item, when a line
  that names an item was read as a fee or a tip and is more than a small part of what the item is sold for there, and
  when the shares of a shared sale do not add up. Where no costs are kept, or a plan earns on what was billed,
  questions about costs hold nothing. The figure of an open month can be lower until you have settled them.
- **Commission: whose sale it is has to be clear.** These always wait, credits too: a sale that a month is locked with
  for somebody else, or for other shares than the invoice says now; one that was given to somebody else by hand; an
  invoice with a code that two people have, that was not only theirs when it was made, or that somebody who has left
  had last; one that names a code nobody has beside somebody's ("AB/ZZ"), or somebody of the team who has no pay plan;
  and one that another record of who sold it gives to more people than the invoice does. Up to 2.1.2 such a sale was
  paid to both, or to whoever the invoice names now, a shared code to the first of the two, and the whole sale to the
  one code that is known.
- **Commission: an invoice paid before its date** counts in the month it was paid, also when it is dated in the next
  one. Up to 2.1.2 such an invoice was in no month, without a word. A month that you locked stays as it is.
- **Pay by the piece:** pieces of a line of which it is not sure what it sold, or how many, wait as well, such as "3 x
  Lamp" with a quantity of 12. Up to 2.1.2 they were paid as they were counted.
- **Commission: an invoice paid long after it was made** (more than 75 days, or the days you set) was in nobody's
  figure. Its payment names it now, so it counts in the month it was paid, and in a month that is locked it stands as
  not locked yet. This needs the permission to read payments at the billing system; without it the statement says so.
  One that is half paid and past its day is listed under the figure until it is paid off.
- **Pay by the piece: a job is on one paycheck,** the one with the day it was paid off, however long ago it was made. A
  job paid in part counted with its first payment and again with its last; one paid after 75 days, or dated later than
  it was paid, was on none. Until it is paid off it stands under the pay sheet with its pieces.
- **Commission: a salesperson code that two people share** is reported, and invoices that carry it wait until an
  administrator says whose they are. A code of their own for one of them is for the next invoices: those from before
  go on waiting, whoever keeps the old code.
- **Charts:** draft invoices are not in units, jobs, or revenue. The split by payment still shows them.
- **Charts hub:** decimal commas, day-first dates, and credits in parentheses in the files it reads count as they are
  meant. It reads its import folder again after the update.
- **Home:** the items sold this month count up to today and leave out invoices that were never sent.
- **Home:** revenue, received, and estimates this month and this year count up to today. The count of your photos goes
  by the day each was taken.
- **Chat:** comparing two periods gives both figures of what was asked, "how much are we owed today" counts everything
  owed, a question about one day is no longer answered for the month, and there is no average of nothing. "How many
  did we sell" goes by the invoice's date, with the count by the date paid beside it. Figures by town keep the whole
  name of a town whose last word has two letters.
- **Estimates:** a total is the sum of its lines, each rounded to the cent, as a billing system adds them. It can
  differ by a cent from an earlier paper.
- **Receipts:** the count on a new receipt leaves out options nobody took and takes returns off. Receipts already made
  keep their text.
- **Doorhangers:** at the finish, houses you did not pass are no longer marked delivered unless you say so, and houses
  with a No Soliciting sign are left out of the count.
- **Projects:** a Project's count of photos is what its reader may see.
- **Ai usage:** calls to the model gateway are in the month's sum.
- **Commission: money passed through.** The only word Core knows for it is "reimbursable". Lines a business names by
  other words earn commission until it lists them.
- **Charts:** first jobs without a source are called "First job - no source given". They are the same jobs. Bands of
  weather run in steps of ten degrees, and bands of miles to the coast are 1, 5, 10, and 25, unless your region pack
  sets others.
- **Chat:** lead sources such as "5 Star" keep their whole name, so a few customers leave "no source". Stored names
  are worked out once more after the update.
- **Estimates typed without an Ai:** something sold by the hour has its rate times the hours ("1.5 hours labor" at
  75.00 was 0, and is 112.50), "65 inch TV mount" is one and not 65, and a price typed after a thing is the price of
  each ("2 shelves $90" is 180.00). Saved estimates keep their figures. With an Ai nothing changes.
- **Surveys:** a batch leaves out somebody who got a survey email within the last 365 days on an older follow-up, so
  it can be shorter than before, and a follow-up can name another job of the same customer, the newest one.

### Security
- **A file read in under Tools → Zorderz Data** no longer names who may hand out sign-in codes on a site that already
  has a word of its own on it, or more than one account. The accounts in such a file belong to another site, so its
  numbers would name other people here.
- **What an Ai is told:** a customer's street is hidden however it is written (small letters, "Via" or "Rue" in front,
  without "St" behind "at", with its apartment, a P.O. box, a map link), and a phone number in any layout. The streets
  of your own customers are known by name; that list stays on your server. Sizes, counts, prices, and item numbers are
  no longer mistaken for either.
- **Messages:** somebody whose access was taken away could still write into a conversation by answering an old email.
  **Estimates:** the Ai reads only photos that the person added, and only an administrator can put another person's
  code behind somebody's own.

**Open in 2.1.2, closed now**
- **Photos and papers:** a visitor without an account could get WordPress's list of the team's files and open them:
  photos kept private, sketches, receipt pictures, and signature pages, often with a customer's name in the file name.
  They are private in WordPress now, new ones get a name nobody can guess, and a visitor gets no list. The logo and
  pictures on your published pages stay public.
- **People and pages:** a visitor could also read who has written on the site, the text of its pages, and, with
  `/.well-known/` anywhere in an address, get past the sign-in page. Lists, feeds, link previews, and searches no
  longer answer a visitor, and strangers can no longer leave comments.
- **Printable estimates and invoices:** anybody with the Estimates app could open every document and the list of all
  of them, prices included. A page now opens only for the people who may open that document in the app, and the list
  only for administrators.
- **Short codes (initials):** a person could type somebody else's short code into their own profile and be shown that
  person's estimates, jobs, and figures. Only an administrator sets it now.
- **Quote marks:** a quote mark in a name, a note, or a title could become part of the page on somebody else's screen,
  and so carry code into it. It is always shown as text now, on every screen.
- **One's own email address** decides whose mailbox and calendar the site reads for an account. It could be changed
  without a confirmation. It is changed on the profile page now, where WordPress sends one first.
- **Leads:** a lead's notes and forwards opened for anybody with the app. They open only for the people who may see
  that lead, and a person without a salesperson code no longer sees everybody's searches.
- **The Ai at the model gateway:** Leads, Knowledge, Stock, Dot Plot, and Prep sent customers' names and details as
  they were written, and so did Estimates without a router. An outside service that is not under zero retention now
  hears only words that are known to be harmless, whichever app asks: every other word is held on your site and put
  back into the answer. Leads and Surveys ask about customers by number. Without a readable list of your customers'
  names nothing is sent. Prep also holds back a line that may name a person, a place, or a price, and shows it to the
  office.
- **Moving a site:** after a move with Company Data, a receipt opened by the customer's street, approved or not. Only
  a receipt's own link opens it now, and that link goes on working after a move.
- **Receipts:** WordPress' own page for trackbacks gave the private link of a receipt to whoever asked for its number.
  It is closed. A receipt's link is told only to people who have the app, and a receipt saved now has no link in its
  record at all.
- **The pay page** could be kept by a page cache and listed by a search engine. It cannot now, and the card service's
  own words no longer reach the customer.
- **Knowledge:** whoever uploaded a file that was there already read the title of that document, also one for
  administrators only. Now only people who may open it do.
- **Exports:** a name or a note that a spreadsheet would run as a formula is written as text, in every export.
- **Gate codes:** a code deleted in the Route Planner still opened for the person walking that street.
- **Knowledge:** whoever may not add documents could still add them from the chat or by email, and by email also
  somebody who has left. A stranger's file, forwarded by one of the team, could call itself a web page and run in the
  browser of the colleague who opened it as a Private document. What a file is, the ending of its name says now, and
  what could run is only downloaded.
- **An answer by email to a direct message** became a document for the whole team while Messages was off, or when the
  line that says where it belongs arrived damaged. It never is one now: it waits for Messages, or its writer is told.
- **Backup sign-in addresses:** Mailbox Identity could add an address that somebody signs in with, or take one away,
  when a profile was only opened. It changes none now; they are kept on the profile alone.
- **The server's log** no longer gets receipt links, the text of an Ai service's errors, the names and email addresses
  that Leads wrote beside its own steps, the place of a photo, who asked for a receipt to be deleted and why, or the
  text of what the billing system and the customer relationship manager answered to Leads, Receipts, Jobs, and
  Doorhangers.
- **Charts hub:** a caller that announces a request and never sends it is let go after 30 seconds.

**Also stricter**
- **Receipts:** a receipt never carries an address that only your staff can open, and its link opens only its own
  photos.
- **Estimates:** a document's change history no longer shows prices to people who may not see them.
- **Inbox:** the chat's document emails follow the administrator's switch for sending from the app, as the Inbox app
  itself does.
- **Chat:** a business fact with a spelling mistake in "who sees it" is refused; it could be saved for everyone. Text
  pasted into the chat no longer opens a website page.
- **Privacy View:** the Route Planner, Charts' survey and canvassing lookups, and Team Roles refuse such an account
  themselves, not only through the theme. An email address, or a link that names somebody, is hidden whole. Links
  that open a customer's receipt, agreement, payment page, or shared document are taken out of everything the account
  is sent. A "no" from either second-factor check in Charts stands.
- **Sign-in:** log-outs are recorded in the activity log, and a sign-in with a code is recorded once. On a WordPress
  network, a network administrator is no longer taken for the shared device.
- **The calendar:** a customer's phone number is no longer written into the entry of a visit.

### Added
- **Projects list:** the list is sorted into Sold and in progress, Open quotes, Finished lately, and Older, each with
  its number. The search finds every project you may open, by name, address, code, or number, however old it is, and
  estimates that only your billing system has, with one tap to make the project. A card says where the project stands,
  its kinds of work, the jobs done, who sold it, and its last activity.
- **An opened project** shows its progress with days, its people (each step says who is suggested and why; confirm,
  change, or message them), what was sold with the sizes first, its invoices and what is still due for those who may
  see money, gate codes for the people the vault opens them for, the notes on its photos, its homes and repairs, and
  the latest photos and documents. "Mark installed" and closing out, each with a history, are there too, and so are an
  email or a call to a customer who said yes.
- **An opened job:** one sheet with who and where, what was sold, its photos, its notes, and its history. It says when
  the shop has finished its part, where the customer came from (saved on the CRM lead, too), and, if you want it,
  which stage its lead is in and who has the next move. A note shared on a job can be copied to the CRM. An
  administrator can make a practice job to try things on.
- **Projects: teams, "Log a repair", and the day of the work read out of your own estimates and invoices** ("Scheduled
  1/6, 10 am"). Each is off until you switch it on under Settings, Zorderz Jobs. Nothing is booked without you.
- **Material orders:** the form fills itself from the estimate and says which lines it used, which it left out, and
  why. "Check before you confirm" lists what to ask. People are told when an order waits for them. The PO shows in
  large type for the counter, and an email to the supplier with the form on it is left as a draft in your own mailbox.
  What the supplier charges shows for those who may see costs. Order forms have a page with a field for every setting.
- **Schedule:** add people to an appointment and see who is free, or remove them, without leaving the editor. Attach
  an appointment to its project. Each person can have their appointments copied into their own Google or Microsoft
  calendar, off until an administrator allows it.
- **Estimates, opened:** an estimate reads as the customer gets it and says where it stands: approved, changed since,
  sent, accepted. Record that a customer said yes in person, by phone, or by text, also from the home bar. Add a
  missing email address, correct the customer, change the reference and the notes, see what the customer wrote, take
  an estimate off the lists, photograph a signed paper right there, or ask an administrator for somebody else's
  estimate by its number.
- **Estimates, made:** change the lines of a new estimate before you save it: words, quantity, price, size, one more,
  one less. What was read waits for you when the app is closed, a long text or photos are read in the background, and
  up to ten estimates in one text are read one after the other. When they come with photos, tap which photo belongs to
  which. What was left out is named and can be put on. Name an estimate's number to give it prices or to change it
  with words; the app asks when one of the same customer has no price yet. Pick a customer you know, and their address
  and phone come along.
- **Estimates, their paper and rules:** sizes can be the team's alone: they stay off the customer's paper and go on
  the lead and to the shop. The Price Book sells a job at one price, with its parts listed by count, and can have a
  price for the customer who does some or all of the work alone. Measurements can be added from photos. The Leads tab
  lists your leads and starts an estimate from one with a tap. Your own blank PDF sale form can be filled in, to print
  or save. Settings say what each role and each person may see and change, who may make estimates, what an estimate
  needs, and whether the shared device may look up a customer's papers.
- **Estimates, returning customers:** a setting brings a returning customer's name, phone, and address in the billing
  system up to date from a new estimate. It is off until you turn it on.
- **A business of one, without any outside service:** an estimate can be typed without an Ai (sizes, fractions,
  prices, and things that are not on the price list), emailed as a PDF from the site itself after you have seen the
  whole letter, given to yourself as a job, and made into an invoice with one press. An earlier customer's address,
  email, and phone are offered for the next estimate. A small setup file fills in the business details and the prices.
- **Who opens a stored file.** The apps look who asks before they show a photo; the web server gives a stored file to
  whoever has its exact address. One rule on your own server closes that. Zorderz → Settings shows it for Apache,
  LiteSpeed, nginx, and hosts with a panel of their own, tries it, and says beforehand whether a customer would miss a
  picture on a receipt or a published page. On Apache and LiteSpeed one press writes it and one takes it out. With it
  on, your logos, published pages, and receipts go on for everybody, and an old link to a photo opens after signing
  in. Off as it ships. Take the rule out before you switch to another theme; lines written from the page go by
  themselves.
- **What is still switched off:** one page under Zorderz, "Turned off as it ships", lists every feature that waits for a
  switch or a value, says whether it is on here, and leads to the place where it is set.
- **Taxes:** list the taxes you charge in the Business Profile, on top of your prices or inside them, with a tax of
  its own for any catalog item. Estimates, invoices, and the Document desk show a line for each, and the billing
  system gets them. Without any, nothing changes.
- **Your paper:** your registration numbers, a customer's own tax number, invoice numbers in your own pattern (such as
  2026-0001), payment schedules of two to six payments, your own words in your own language on estimates, invoices,
  and the agreement page, the days until an invoice is due, and US Letter or A4.
- **Ways to pay:** the Business Profile holds them, and every printed estimate and invoice names them. A new site
  prints none until you fill them in.
- **Commission:** choose a person, a month, any days, and the kind of invoice, and read the whole statement, invoice
  by invoice. The pay sheet for people paid by the piece shows the jobs behind it. An invoice opens as a full sheet
  you can print. Pay rules on the settings page: what a part-paid invoice earns, how a shared sale is divided, what a
  plan earns on, least amounts, who sold it, and who sees costs. "What was sold" lists every paid invoice by kind of
  goods and by brand, with a CSV, and "Find sales without a salesperson" gives them to somebody.
- **Commission: sales in question.** An administrator reads on the statement which line it is about, what the sale
  would earn, and two buttons, with an Undo: pay it as it was worked out, or pay nothing on it. The Review tab has the
  same, says for each month what is waiting, and lets you say whose sale it is, over the code on the invoice too. The
  menu of the dashboard says how many wait. When the invoice asks something else later, the sale waits again; one you
  refused stays refused until you take that back. What is settled after its month was locked stays on the list until
  that month is locked again, and a month is locked only at the sum the page showed you. A salesperson reads that
  their sale is being looked at, or that nothing is paid on it, without costs or other people's names. The chat and
  the home bar say how many sales are not in the figure.
- **Commission: errors and omissions.** A tab of the settings page lists where a commission may have been counted
  wrong: a sale counted in two months, a discount added instead of taken off, a sale counted and never paid, one that
  is paid and on nobody's page, one of which only a part was counted, one counted for the wrong person or locked in
  another month, one that is part-paid now, and what the app was not sure about. Each opens underneath: the person,
  the sale, what the app said beside what the invoice says, line by line, and the invoice itself. Any invoice number
  can be looked up the same way. You mark a problem as looked at, written off, or settled by hand, with a note; when
  its sum or its reason changes later, it is open again. It says whose months nobody has opened yet, because what is
  missing there cannot be told, and it knows pay periods that are no calendar months. Only administrators who may see
  costs and other people's commission see it. It reads, and changes nobody's pay. The number on the tab is counted
  once a day.
- **Commission: other people's figures.** An administrator who was denied "Others' Commission Details" does not see
  the tabs Review and Calculations either, and settles nobody's sales.
- **Commission: what things cost.** A page for the cost of each item, for each piece, as a share, or by formula, with
  its history and a CSV out and in. A cost can begin with a month, so the months before keep the one they had, and
  after a change you read which open months it moves, and by how much.
- **Commission: priced lines read with care.** From a month you choose, the price of a line helps to tell new goods
  from work on goods that are there already, a pair from a single piece, and a finish or an extra with a cost of its
  own. The page shows what would change before anything does. The pay sheet shows whoever pays a second, more careful
  count beside the one that is paid. The Charts hub reads the same facts from its pack.
- **Commission: work at the customer's place.** Pieces you do there can be left out of the pay by the piece: you say
  which words tell so, for which kinds of piece, and from which month. They still count as sold.
- **Commission: an estimate by the piece.** Where nobody is paid by the piece, a checkbox under "Piece rates" says so:
  the sheet then calls its sum an estimate, for the person and for you, and promises no pay. The sums are the same.
- **Commission: shared sales.** A month you lock keeps who had which share, and its statement shows it later too; for
  a month locked earlier it says that this was not kept. When a name in a question to the chat fits nobody, the chat
  asks which person you mean.
- **Surveys:** a batch shows whom it chose, with a tick for each customer, before anything is made. Search for a paid
  job and add its customer, or leave somebody out with a reason. Adding a customer by hand says when they were
  surveyed before, and asks when that was within the year. See earlier batches, follow-ups that wait too long, and a
  card with everything known of a customer. Pass a call note on to a colleague as a task. Record a review by hand,
  leave companies out, and send a test email to yourself.
- **Receipts:** a PDF file of a receipt with its photos in full size, a QR code, before photos, "Photos to sort" while
  you still remember which house a photo is of, a check for photos that may be of another house, and a page for every
  sentence. A material that comes in more than one grade or color: pick it, or let Zorderz read it from the job; two
  grades on one job get a second card. Where the invoice, the shop, and the notes of the job do not name the same
  grade, the receipt prints each grade they name, and says that your records name them, not that both were used. Older
  notes about the customer are told to whoever reviews the receipt, and are not printed. An administrator reads which
  record says what; everybody else reads what their account may open. Pick one, and the receipt states that one.
- **Projects:** what happened to each invoice, by day: sent, opened, reminded, for those who may see the Project's
  money. It is read from the billing system once an hour at most; older invoices come in over some hours. Where a team
  sees its Projects, a search offers the team's estimates too.
- **Schedule:** an opened appointment says for each person whether it is in their own calendar.
- **Prep:** choose the color to cut, or let the newest invoice or estimate decide. A material kept in more than one
  grade has the grade beside its color. Type or photograph the sizes of a job that has no CRM note. The settings page
  has the list, the words of the material, the shapes you buy ready-made, and upcoming production, which has
  "Refresh".
- **Route Planner:** the tags a survey listens for, with their marks and choices, come with an Identity Pack or are
  typed on its page, which names a line it cannot use.
- **Stock:** an item's own sheet with its last 100 changes, a list of what to order, and a question before received
  goods are added. The Item Engine has rows and boxes where it had JSON.
- **Chat:** add files to a question (text on your own server; pictures and PDFs only when an administrator switches
  them on), stop an answer, type the next message while one is being written, and search, rename, pin, and delete your
  chats. Ask what is on file for a customer, where a project stands, what is on an invoice by its number, how people
  paid, how long it takes from estimate to payment, who the new customers are and what brought them, or what you
  talked about last week. A salesperson can ask about their own work.
- **Chat: things it can do for you,** each after a card that shows exactly what will be written: give a lead to
  somebody or add one (the card shows the open leads that customer has already), email a document from Knowledge, post
  in a team channel, change the lines and prices of an estimate in words, or send it to the customer. An estimate
  opens in the chat as its paper.
- **Chat, "Show this screen to a customer"** turns company figures, records, earlier chats, and changes off for up to
  four hours. If you allow it, it shows that customer's own estimates and invoices and your list prices; you say who
  looks on before it begins.
- **Chat: advertising and website visitors.** Connect Google Ads and Google Analytics under Zorderz, Credentials.
  Both are off until you do.
- **Chat on the shared device:** it may ask questions there, if you allow it under Zorderz, Chat (off). It gets
  counts, prices from the price book, and how things are done, never a customer, other money, or a person's figures; a
  town with only one customer is not named. Its one chat is deleted every day. You choose which model answers there:
  the same as everybody's, or the quick one, which costs less.
- **Chat: share a chat** with the administrators, or all of them, if you allow it under Zorderz, Chat (off). The
  person stops it at any time and sees who opened what, and each reading is in the activity log.
- **Chat, longer answers:** a few questions that go with yours are offered while one is written, a notice says when a
  deep research report is ready or its plan waits for you, and the file of estimates says when each was accepted, with
  its first invoice and the day that was paid (five columns at its end).
- **Chat:** "Which finished jobs have no invoice?" also lists accepted estimates whose customer was visited and never
  invoiced. The Scheduler's settings list the words that mark a visit as a look and not the work.
- **Dot Plot** has something to plot: estimates, photos, projects, invoices, surveys, reviews, leads, commissions,
  hours, and appointments, by person or by project. Save a plot for the team.
- **Email** can read every folder of a mailbox and move an email to any of them. Off until an administrator presses
  "Read every folder" under Settings, Zorderz Inbox.
- **Leads:** what you sell, taken from your catalog or typed, your season, which pipeline a lead goes to, and who works
  where, from Territories or a list.
- **Notes:** "Tell the people on it" sends the people of a job a message about your note.
- **Settings:** "When we work" with up to two stretches a day; "Notices for the field and the shop"; "Addresses on the
  map", with the United States Census Bureau's free service or one of your own, off until you choose it; earlier price
  lists, what changed, and a way back; a list of place names for your region; YouTube videos in Messages.
- **Identity Pack:** add a pack from your computer, look at every change, and take its files away again. Many new keys;
  `identity-packs/README.md` names them all.
- **Invoices:** type the number printed on a FreshBooks invoice to put a pay link on it. It has to be the same
  customer's, the invoice keeps every line, and when it has a pay link already, you are asked first. "Paid twice"
  shows a second payment and gives it back, and "Check with the card service" puts the page right after a refund made
  elsewhere. The receipt email and the thank-you page can have your own words.
- **Gate code key:** count and seal codes that were typed before codes were sealed, see who opened one lately, and add
  your own words for a code.
- **wp-admin:** when a form is refused, Zorderz offers to put back what you typed.
- **Ai usage:** "What an outside Ai may be told" says what such a service hears, takes your own product words and
  towns, and shows what a line would become.
- **Countries:** postal codes of any country in Territories, Doorhangers, Route Planner, Leads, and Charts. Weather
  limits, distances, and walking speeds in metric where the business is metric.
- **Set your clock:** a new WordPress goes by world time (UTC) until somebody chooses a time zone, so hours, visits,
  "today", and quiet hours were hours away from your day. Home now shows an administrator both clocks, with one button
  to take this device's time zone. The health check says so too, and the install guide has a step for it.

**Privacy View and sign-in**
- **Ask to see:** an account in Privacy View can ask to see one photo, with a reason. The administrator it may message
  gets one notice, sees the photo, and allows it for an hour, denies it, or takes it back. The photo is redrawn, with
  no place, camera details, or file name.
- **Aggregate figures:** a level that lets such an account ask Charts and the chat for totals over groups of five or
  more customers, never a name or a list. It needs a passkey, Charts' own switch, and the hub's.
- **A second reader:** a model on your own hub can check free text for names the rules missed, and hide them.
- **A passkey** can be required of an account in Privacy View. After its sign-in link or code, each new sign-in waits
  on one page until a person confirms it at the computer. Only an administrator adds or removes one, in their own
  browser, and every administrator is told by email.
- **Test records:** such an account can try the work without changing anything of a real customer's: test estimates,
  the Project, job, and visit that come of them, searches for leads with made-up names, orders in Prep, receipts, and
  trailer and sign logs. Only the account and its administrator see them. They are in no count, and never go to the
  billing system, the customer relationship manager, or a Company Data file. Each app has its own switch, and you
  choose the words a made-up customer's name begins with.
- **A Project marked as a test:** an administrator can mark an ordinary Project for such an account. It may then write
  notes, book a visit, and make a receipt there, and sees its photos as they are. Everybody else goes on seeing the
  Project, but Prep hides its jobs from the shop until the mark is taken off.

**Ask bar and contact cards**
- Words a phone's dictation gets wrong ("open massages") are read as what was meant.
  Add your own words in an Identity Pack.
- "Remind me to ..." saves a reminder in Notes, and "three door-hanger routes in Northtown on Saturday" plans them.
- With a geocoder set, address links on Apple devices pin the house itself.

**Camera and Media**
- **Photo check:** every photo added is judged from its own details, in milliseconds and without a model. Softer signs
  (no place, an old date, an Ai edit) are only recorded. Other apps can ask whether a photo may stand as proof.
- **Add 3D:** spatial photos and videos and 3D scans go whole from the phone to your own store through the media
  gateway; WordPress keeps a small preview. A file that has lost its 3D on the way is left out. "Add anyway" keeps it,
  and it is then called flat.
- **Photo reader:** the Charts hub looks at a small copy of each new photo and says whether it shows one of your yard
  signs, one of your trailers, or handwritten notes. "Watch only" keeps the readings for an administrator to mark
  Right or Wrong; "On" also hands a photo of your sign or trailer to the Route Planner, once.
- **Photo reader, your own kinds:** where your Identity Pack says what your photos can show, the readings say which
  kind it is, with a question mark while it is the reader's draft, and the list goes by kind. A kind can have the
  sizes it comes in: "about 10 x 20" when it was measured in the photo, "usually" when only the kind says so, in
  inches, centimeters, or millimeters. Bring a list (a CSV) that names photos already in Media: one press puts the
  names on as labels and tags, a later list corrects what it has a column for, another press takes them off, and a
  label a person set is never changed.
- **Product look:** describe what you work on in your Identity Pack, and the reader drafts the kind and count it sees.
  An administrator confirms, and the photo is tagged.
- One-tap filters in Media: a person, Notes, For me, Today, Week, Here, Private, a keyword, or one day, and a chip for
  videos.
- A note or drawing on a photo tells the people it is for with one notice that opens the photo, never with the note's
  words in an email. One press shows your drawing to the team.
- Camera: tap the last photo to look at it without closing the camera.

**Notes** (new)
- Short notes and reminders, "Just you" by default or "Everyone on the job". A note finds the job where you are
  standing; "Not this job" takes it off.
- A reminder comes up on your Today list on a day, on the install day, or the next time you are at the job, with Done
  and Undo. Nobody is sent a notice.
- From the ask bar: "Remind me Friday to ...", "Remind the crew on the Rivera job to ...", "Note to self ...".
- A reminder that names a job which is not found asks "Which job?" and offers the one where you are. Nothing is saved
  until you choose, and so it is with a word that may be a name or only a word ("the green house"), and with a house
  number and a street ("we start at 1450 Quarry").
- What you tell with "that" stays as you said it ("that the install moved to Friday"), "tomorrow" is written as its
  day, and an hour or a part of the day stays in the note's words.
- Notes written beside a yard sign, a trailer, or a door-hanger walk are kept with it.

**Schedule**
- **Book a visit** from a job in one short sheet: who goes, a day, a start, and an end. It shows who is busy, offers a
  free time, and has an Undo. Move it, change its helpers, or cancel it the same way.
- **The Week:** a row for each person, with visits by street and town and everything else as busy time. It lists sold
  work that still needs a day. On a phone, one day at a time with a swipe.
- "Which job?" finds a job by customer, street, or code and books it.
- **Ask for another time** when somebody else set yours: on the job's card, on the visit in the Week, or in the
  calendar, with a word why, or ask to have it taken off. Whoever set it, the crew lead of whoever does the job, and
  the administrators are told and answer with one tap; a yes moves the visit and its job, and whoever asked is told
  either way. Moving the copy in one's own Outlook calendar asks, too. A business may also let everybody move their own,
  or have only whoever is in charge set times and book the visits.
- What your visits are called, how long they take, and which times and days are offered are settings.

**Jobs and Projects**
- **The next step:** an opened Project says what comes next and whose move it is, with the visit on the calendar to
  book or move, and a quote to follow up with an email, a text, or a call. A "Follow up" filter finds those quotes.
- **Marketing,** beside Customers: the door-hanger walks, trailers, and yard signs your apps log, now, coming up, and
  done, and a small card for them on the home screen.
- **My next** also lists quotes to follow up, groups of leads, and signs and trailers to pick up, with Coming up
  below.
- **Is it finished?** After Done in the camera at a customer's house, Jobs can ask once whether the work is finished.
  One tap marks it, with an undo the same day. It asks only when there is no doubt which job it is.
- Take photos from a job's card, and they are filed with that job. A Photos sheet suggests others to confirm; a No is
  remembered.
- An opened Project shows its photos: added by hand, of its jobs, taken near it, or naming its customer. A neighbor's
  photos show only to people who work on that Project too.
- Notes and reminders on a Project, and an address that opens the map on the house.
- Photos of two neighboring houses can be told apart by the property lots a region publishes, once you set that up.

**Surveys**
- One review email to an address in 365 days, whichever follow-up it is on (the number is yours, never under 180).
  "Send again" still sends, after a question.
- A batch works in short steps and keeps its place: if the page is closed or the billing system stops answering, the
  next press goes on from there, on any device.
- Batches run while the billing system is down, from the copies Commission and Estimates keep, and say how old they
  are.
- The review email in your own words.
- A business that does not call its customers may send the review email first (off by default).

**Leads**
- **Email on a lead's card:** a draft for that one customer, from what they bought and when, in your business's voice
  and the sender's own style, never too like the others in the group. Send it from your own mailbox with five seconds
  to undo, or open it in your mail app and mark it as sent. What you change teaches your later drafts, with the
  customer's details taken out.
- **Asked not to be emailed:** mark it on the card, or with a tag in the customer relationship manager, and Leads
  writes them no email.
- **Lead groups:** pick the leads of a search, name the group, give it to someone, and work it one press at a time. A
  group shows what is left and how it went, and closes itself when nobody is left to contact.
- Every lead keeps a trail (assigned, called, contacted, skipped, given to someone else), and each step is one line in
  the customer relationship manager.
- **Log call:** how it went, a note, and a day to call back. Pressing Call asks, too.
- A search with a town, a postal code, or a spend range asks the site's own copy of the billing system first, so it is
  faster and says at once when nobody matches.
- You choose which invoice lines are no purchase, which companies are never leads, and which field of the customer
  relationship manager holds the territory.

**Prep**
- Each job can be checked against its newest invoice, or its estimate, before it is made. What does not match waits
  for the office, with the reason in plain words, and can be released. Where the bill is newer and the piece was
  measured in one size, the count is brought to the bill. A line that gives something back is read by its words and
  its price: a piece plainly taken off is not made, money given back takes no piece off, and where it can be read
  either way the office is shown the line and asked.
- **An order from a photo:** photograph a handwritten page, and an internal order is filled in, or the panels of a
  long run. Prep checks each number, asks about any it is not sure of, and saves nothing until you say you compared
  the rows with the photo. The photo is not kept.
- **Orders from the shop:** people you name can send one. It waits outside the cutting list until the person it goes
  to cuts it or gives it to someone.
- A row can be marked as already cut, and an order as a customer's job, which the year-end page lists apart.
- The kinds of piece you make, their standard sizes, a blank with a margin, a spare sheet, and the roll tried first
  are settings. With none of these set, the plan is made as before, from the rolls you list.
- A second reader stands behind the first, inside one time limit you can set (52 seconds). When neither can read, the
  screen says why.
- The edge you leave, the longest sheets, the smallest offcut you keep, and the roll that wins a tie are settings, and
  an Identity Pack can fill them.

**Receipts**
- A receipt is built from the invoice and your photos, with the count, what was done, your materials, and your closing
  words. A looked-up invoice needs no Ai.
- When the lookup finds no invoice, upload a picture or a PDF of it, and the Ai reads it. Before you approve, Receipts
  says what to check.
- Photos load through the receipt's own link, so they show even when your host refuses direct photo addresses, and
  close with it.
- Your own sentences and material cards from an Identity Pack, and your license line from the Business Profile.

**Estimates**
- **The Document desk:** make an estimate or an invoice from a phone or a computer, email it, record payments, make
  an invoice from an estimate, void it, and download a PDF made on your own site. Customers' details are locked before
  they leave the site. The desk's own numbers begin with DESK (DESK-E-0105-R4HW).
- **A page for the customer** of each document: read it, approve an estimate with one press, see what an invoice still
  owes and how to pay it, and download the PDF. A link works for 90 days after the last email (choose 7 to 365) and
  can be turned off. The desk shows whether it was opened.
- **Earlier documents:** open the estimates and invoices your billing system made from this site's copies, send one
  again, or take a payment on it. What an invoice still owes is told, and a payment taken, only while that copy is
  less than a day old.
- **A sealed history:** a second, locked copy of every estimate and invoice of your billing system in a database of
  your own, kept in step by itself. If the website's database were lost, it would still be there. Administrators look
  a document up by its number. Making a second invoice from one estimate asks first.
- **Sending to the billing system,** every five minutes, without an email to the customer. Nothing uncertain is sent
  twice: it waits under "Check by hand".
- **When the billing system does not answer,** Estimates goes on: make, change, price, send, and accept estimates as
  on any day, under one number, and they get to the billing system by themselves once it answers. What somebody
  changed there meanwhile stays, and an administrator is asked where it cannot be known. Turn it on under Document
  desk, Admin; try it first in "practice", for half an hour and test customers only. Salespeople need the Document
  desk among their apps for it to cover them.
- **From an opened estimate or invoice to the Document desk:** while the billing system does not answer, or where only
  the desk has the document, the desk opens in the same window to send it, make its invoice, record a payment, and
  save its PDF. The desk also makes an invoice from an earlier estimate and saves earlier documents as PDF.
- **Without a billing system,** the Document desk can make your estimates for good: New Estimate makes one you can
  email and your customer can approve.
- Administrators get an alert when sending to the billing system needs a person, and the desk's Admin page says in one
  place how it stands. The paper sale form can be printed while the billing system does not answer, and says how old
  the estimate on it is.
- **Where open estimates stand:** a line under each open estimate (not opened, quiet, resting, one last check,
  replied) in your own number of days, with an email, a text, or a call beside it. The Ai drafts the words, you send
  them from your own mailbox (with five seconds to undo) or your phone, and one press records it.
- **A lead for an estimate,** made once and in the background: the customer, the lines, the total, and the
  salesperson. Follow-ups, saved changes, and added measurements then find it.
- For owners and administrators, History opens on what is open, with counts, a find box, and each estimate's place and
  main item, and an Invoices tab shows what is paid, owed, and overdue, the Document desk's own invoices included.
  When the billing system does not answer, a document opens from this site's copy.
- A saved change can be noted on the estimate's lead, and lines changed in the billing system itself are noticed and
  shown.
- Raising the count of a piece Prep makes asks the size of each extra one and adds it to the measurements on the lead.
- **Side notes:** name anything that has a side, up to five kinds, and the team sees which side while the customer
  does not.
- You may allow lines without a price beside priced ones.

**Commission**
- An optional copy of the billing system's invoices makes long periods quick and answers while the billing system is
  down. "Keep it, compare only" checks it against live counts first. Access codes are taken out before anything is
  stored.
- The page of the copy says why a check differed: missed by the copy, changed a minute ago, overdue by the date.

**Chat**
- Questions about sales, estimates, money owed, and customers are answered from the site's own hourly copy of the
  billing system, exactly and with no Ai call where a rule can answer. The answer says how far the copy reaches. Dates
  are read the way your business writes them, and a date that could mean two days gets no figure.
- Short price questions ("3 of an item, 24x36") are answered from the price book, with the math. The shared device can
  ask them once an administrator allows it.
- "How many ... did we sell last month?" is counted by Commission, not by the Ai.
- **While your billing system cannot be read,** the chat answers sales questions from the site's own copy, up to two
  weeks old, and the server prints under the answer how old the figures are. A later answer that repeats one of them
  says so again. Only a question whose every word is plainly about sales is answered. Whatever could be about pay,
  commission, or what somebody is owed waits, and so does a "yes" to the chat's own offer to work it out.
- A message or an email drafted from the site's copy says how far its figures go. You see the sentence on the card and
  can take it out. Deep Research gives no billing figures while the billing system cannot be read, and says so.
- "How many did we sell by month this year?", "Which month did we sell the most?", and "Did we sell more in November
  than in October?" are answered from each month's own count.
- "June sales by year" shows that month, or a quarter, for every year on file. The list of accepted estimates never
  invoiced reads "since the 5th", "June 5 to 12", or "no older than 30 days", in the order your business writes dates,
  and says so first when it cannot read one ("early June").
- Your business's email voice (`voice.yml`, `email.voice`) for every app that drafts an email.
- The business's facts can be exported and imported as a CSV file, with the reason for each row that could not be
  read.

**Team Roles**
- The company's trucks, vans, cars, and trailers: assign one, take one off the list, and mark Can or Can't on a
  person's page. Everyone sees which vehicles they may take, and why. You choose which ability decides when nobody was
  marked.

**Lessons** (new)
- An administrator gives a person the address of their own training page (Zorderz → Lessons pages), and that person
  gets one button that opens it.

**Doorhangers**
- A walk is a loop: park at a corner, walk one side of the streets, and come back along the other. Large roads are not
  crossed in the middle of a walk, and the map shows where to park and how long it takes.
- A walk through a private street says what is known about its gate, and you can report the gate from the walk
  (locked, open, got in with the code, turned away), with or without signal.
- A No Soliciting press can be taken back until the walk is finished.
- With the hub's street facts, hills change how many houses a walk gets and which way it goes.

**Route Planner**
- **Say it once:** "Three door-hanger routes in Northtown on Saturday from 9", typed or dictated, is planned and
  checked, and one press makes the routes. What was not understood is said, and nothing starts on a guess. Choose what
  counts most: homeowners, big lots, near your customers, and more. Routes run from a corner back to the car and keep
  away from schools and places of worship at their busy hours.
- **Park the trailer:** one tap gives three spots on a map, with the reasons for each (the way out of a neighborhood,
  homes that pass, schools, what the survey noted for a whole block or more, the forecast) and when it must be back. Book one ahead, move it, or call it
  off; a trailer is never in two places.
- **Place yard signs:** corners spaced apart and scored, booked for a day, and placed pin by pin with a photo at each.
  Up to three customers' homes nearby are offered to ask. The homeowner's answer is kept on the Project, and a home
  that said no is never offered again.
- **What each place's own rules say** about signs and trailers: the section, a link, and the date, read by the Ai from
  official pages. An administrator can confirm a reading, correct it, or write the rules in. "Not clear" and "not
  read" are said as they are.
- **Zones:** circle an area with one finger and say Focus here or Keep out. Owners and administrators draw the team's.
- **Log the trailer** and **Log yard signs:** one tap makes the log and opens the camera, and the photo proves where
  and when. A log counts once its photo passes the photo check. With the photo reader on, a plain photo of your sign
  or trailer becomes your log, "not confirmed yet"; when the app cannot be sure, it asks you one question.
- Pick-ups with a photo, due dates, signs ticked off one by one, and a count of each design: owned, out, missing, and
  free. Owners and administrators see who logged, changed, picked up, or undid what.
- **Gate codes from your invoices:** the Charts hub finds and seals them, and an administrator brings them into the
  vault street by street, without seeing one.

**Charts**
- Doors to your own hub, each for one thing: reading a note, a photo of a handwritten order, or what a photo shows;
  checking the text an account in Privacy View is sent; how many customers live on a private street; what a street is
  like to walk; and gate codes, sealed so that only your site can open them.

**Inbox**
- Estimates, Leads, and the Document desk can send one email from a person's own mailbox, only when that person
  presses Send there.

**Your own words and rules**
- An Identity Pack can name far more: the kinds of a document in Knowledge and the words of a price list, the kinds of
  a project and how a job is closed, how purchase orders are numbered, the words for a repair, what a role may see,
  the words people near you use for a place, hazard zones and past events, and the words that are safe beside a
  customer's name. `zorderz/identity-packs/README.md` lists every key.
- **Commission, "Reading invoices":** a settings page for your places, your product words, remarks that are no sale,
  the work done again that you sell ("rekey"), and how far back to look for payments. A Charts hub reads the same words
  from its pack (`counting: work_again`).
- **Charts hub:** a region pack names its own hazard, past events, sightings, communities, districts, and seasons, and
  says what people call them.
- **Commission, "Calculations":** administrators see the newest 50 calculations. **Inbox:** administrators see who
  read whose mailbox, on the settings page.

### Changed
- **Less to read for each request:** the apps read a class file when it is first needed, not at the start. A server
  without PHP's code cache (OPcache) answers sooner for it and needs less memory; one with the cache notices nothing.
- **The home screen asks for less:** an app asks the server for its data when it is opened, or when its card on Home
  comes near, not when Home opens. Opening Home took about 47 requests and takes about 13, so the first app you tap
  answers sooner on a small server. Notes still counts what is due today for its icon, and a delivery, a half-made
  plan, or anything waiting on a phone to be sent goes on at once.
- **Changed screens arrive at once:** the address of every script and style carries the time the file last changed.
  Some apps' addresses carried only a version number, so a browser could go on using an old script after an update.
- **My next:** sold work has its steps as soon as the customer says yes, before a job is made. The office gets "Send the
  invoice" and "Waiting for payment".
- **Estimates:** Open shows the amount, the day, the status, and what is missing, and a sent estimate stays there until
  the customer answers. An estimate counts as accepted when its agreement is signed, also on paper. Approve and Send
  wait for unsaved changes. Your usual terms also stand on estimates made in the app.
- **Prep:** the list runs by install day, soonest first, and says "25 of 41 jobs". Paid jobs whose sheets were printed
  leave it. Pieces that come to more than was sold wait for "Go ahead anyway". A new site starts with plain cutting
  numbers and names its places in its own words; a site that already cuts keeps its numbers.
- **Stock:** what things cost, order totals, and the value of the stock are shown to the owner and administrators only.
- **Stock:** counts are said in the item's own words, with what the shelf should hold.
- **Receipts:** the owner and administrators choose from the whole team's photos.
- **Receipts:** a receipt's link hands out only the files that were put on the receipt, and only while they are the
  same files.
- **Commission** opens on your own figure for this month. A period longer than a month is the sum of its months. What
  waits for a person says why in plain words, and the form for a cost suggests this month as its beginning; empty it,
  and the cost counts for every month that is not locked.
- **Chat:** an answer's figures are checked against everything it was written from. Sums, averages, and prices from
  your documents are no longer held back. An answer says when a total does not match its rows, or when a document is
  given to a customer its record does not show. With a rest period set, a second email to a customer inside it is
  asked about before it opens.
- **Invoices:** Refund asks the card service first what went back already. A payment that is not what was asked is
  told to the office, and the customer gets no receipt for it.
- **Notices:** a person in the field or the shop is told when a job or a project step is given to them.
- **Projects:** the list's buttons take less room on a phone, and an opened project is shorter. The settings of Jobs
  have headings and links to them.
- **Projects:** while the billing system does not answer, an estimate can still be made a Project. Its lines and
  street follow by themselves.
- **In wp-admin,** wide tables are lists on a phone, with the name of the column beside each value, and the first line
  of the Zorderz menu is called Settings.
- **Without a billing system, a CRM, or an Ai,** screens leave out words and buttons about them, and the chat says
  what it needs.
- **Short codes:** a code that is also a word on paperwork (EA, NA, PO) means the person who has it. The profile says so
  while you type it.
- **Jobs:** a job can be given to yourself when nobody else is there, without a setting. Each line of an estimate
  starts on its own kind of work, and 1.5 hours stay 1.5.
- **A person's profile:** "Salesperson Initials" is "Second salesperson code" now, stands under "Salesperson Code",
  and says when it is needed. What you saved stays.
- **Surveys:** before review emails go, the page asks how many and lets you pick. The CRM lead names the customer and
  carries every job.
- **After an update** the app reloads itself once, if you have not started anything. If a script does not arrive, a
  Reload button shows.
- **Doorhangers and the Charts hub:** a parcel's number is called `parcel` everywhere. Older files and exports still
  work.
- **Agreements:** a business outside the United States that chose no legal pack has none, and the page says so.
- **Company Data takes every app along:** all records and settings, the documents and signed papers in the apps' own
  folders, and the marks on photos. The page says before what goes, what stays, and why, and lists every area with its
  count afterwards. A site of any size fits, because rows are written a page at a time. Every value is looked at: a
  key somebody pasted into a message is taken out, and you are told to change it.
- **Amounts abroad:** the Document desk, Estimates, Prep's settings, and Commission's tax areas take and show amounts
  in your own number format ("1.234,50"). One that could be read in two ways is refused with an example: "Edit lines"
  no longer takes "12,50" for 1,250 where you write a decimal point. The papers of Estimates, payment schedules, the
  invoice in Charts, and Stock's order totals carry your currency's sign and code, and leave cents out where the
  currency has none. The chat writes numbers and dates your way.
- **Words on screen:** one name for each thing: email, the CRM, the site's Ai, and your own word for a postal code.
  The tile and the screen of the Document desk carry its name, and Leads' "Full Batch" button is "Full Search".
- **Address links** say the business's country after the address, so a device without GPS no longer opens a street of
  the same name abroad.
- **Ask bar:** plurals and near forms open their app ("schedules", "drawings").
- **Camera:** a photo the server refuses says why, offers only Discard, and is not sent again and again.
- **Media:** a photo is "Visible only to You" or "Visible to the Team". Photos that were public stay open to the team.
  After you add older photos, Media says under which month they went.
- **Schedule:** people who may hand out jobs can put a visit on a colleague's calendar and move or cancel a booked
  visit. Free times are looked for in the business's usual hours when those are set.
- **Jobs:** a look at a job before the sale is a visit of its own and no longer counts as the install; visits booked
  before stay as they were. Photos you took with the app's camera and filed to a job count as its finish photos.
- **Jobs:** a finished lead gets the outcome whose name says that the work is done, without a setting.
- **Surveys:** a batch looks each customer up itself, reads the whole list of paid invoices instead of its first page,
  and leaves out only the customer it could not look up. A billing system that hiccups is asked again; one that does
  not answer is left alone for a few minutes, and the screen says so.
- **Surveys:** a batch counts a customer's year from their last survey email too, not only from the day the follow-up
  was opened, and asks about the newest of several paid jobs.
- **Leads:** leads can be worked while a search runs. A second email to one customer within a day goes only when you
  say so, and one that may have gone is never sent again by itself. When the Ai cannot widen a product filter in time,
  the search goes on with your own words and says so. A search silent for ten minutes is closed out.
- **Leads:** invoices collected from a saved card are looked up first, and a search goes on without them when the
  billing system does not answer in ten seconds.
- **Prep:** prices are taken out of the notes in your own currency too. "Auto" names the roll it tries first when you
  set one. With a decimal comma, a semicolon stands between the parts of a line in the roll and cost lists
  ("36;white;1,25;1"), and a line that cannot be read is named after saving. Remove always asks first.
- **Receipts:** a receipt with no count on its invoice says none and tells the reviewer. The same street in another
  town, or another unit at one address, gets a page of its own.
- **Estimates:** an estimate is saved in the app before it goes to the billing system. If that does not take it, it
  stays under a number of the app's own (EST-0001), you are told why, and approving it tries again. Saving no longer
  waits for the customer relationship manager. The review of a save opens under its button and says what each line was
  and becomes. An estimate that became an invoice stays invoiced when its approval comes later.
- **Invoices:** Refund stands beside each payment. An invoice paid less than it asks, or in another currency, reads
  "paid, please check". In the CSV file, `amount_usd` and `refunded_usd` are now `amount` and `refunded`, beside the
  currency.
- **Commission:** staff who may see other people's data can ask the chat for the company's unit counts; before, only
  administrators could.
- **Chat:** learns every staff member's writing style, not only administrators'. A habit becomes a rule after the same
  change on three different days, and you can see the habits it is watching.
- **Doorhangers:** the GPS ticks a house only from its own side of the street. A tap always ticks, and finds a house
  it just missed. A route planned in the app is in your own next steps on its day.
- **Route Planner:** its trailers are Team Roles' vehicles where Team Roles is on, lengths and hours are in your own
  units and clock, and school days are one list with Doorhangers. Of the codes found in invoices, only a gate's opens
  for the person walking that street that day.
- **Plainer defaults:** sizes, amounts, dates, clock times, phone numbers, postal codes, and paper follow the
  business's country and settings in every app.
- **Papers of a new site:** the line that says where the job is reads "Springfield (AB)", the line that says who made
  it "Prepared by: AB", and a document has a reference only where your products have a code or somebody types one. An
  updated site goes on writing all three as before, also when it moves with Company Data.
- **A new lead without a visit** is called a stub on some screens. They say now what that is: an estimate without
  prices yet.
- **Sample company:** its saved chats answer from its own data.
- **Chat:** "How many boxes have we ordered from ... this year?" is added up from your own email, an order counted
  once.
- **Doorhangers:** the export's columns for hazard zones and past events stay empty for walks recorded before until
  their facts are read again.
- **Prep** reads the day in a billing document in your own order of day and month, and a cut plan's square feet use
  the roll each sheet is cut from.
- **Quick-ID:** the email pattern decides about capitals: `{first}` or `{First}`.
- **Media** is given to people like any other app.
- **Passkeys and registering:** with some page caches both failed with "out of date" on every press. Their pages keep
  a clock of their own now.

### Fixed
- **Privacy: the Ai gets no phone numbers, addresses, or access codes from other countries.** Phones and streets were
  hidden only when written the North American way, and access codes only when named in English. Now "+49 30 1234567",
  "612 345 678", "Beispielstraße 12a", "Calle Ejemplo, 5", and "Türcode 4821" are hidden as well, by the country of
  your Business Profile, and codes in eleven languages everywhere.
- **Privacy:** when the Ai writes a customer's code back in other brackets, or in none, the name is still put back, in
  every app. A code that was not sent is never a name, and no estimate is saved with one.
- **Projects:** a material order could never be confirmed, because it got no PO. A size from the estimate did not reach
  the order. A business with more than 60 projects could not find the older ones.
- **Jobs:** in single-operator mode you can give a job to yourself. An opened project shows the customer's other
  estimates, and a repair stands under the kind of what was repaired.
- **Chat:** ordinary answers were replaced by "I can't state that with confidence". Answers about emails showed code in
  place of the messages. Planning a door-hanger route always failed after Confirm, and leaving a customer out of
  surveys said it had failed when it had not.
- **Chat:** "Open in Email" opened an empty Email app. The draft now stands in the composer, and the rest period
  between emails knows of it. Tables on a phone no longer split dates and names in the middle.
- **Surveys:** a customer whose lead was closed as lost or cancelled in the CRM could still be emailed. Leaving out
  somebody who had no follow-up recorded nothing.
- **Surveys:** the customers of a batch can be read before you open their follow-ups, and a firm without a person's
  name is on the list by its name.
- **Prep:** a slow answer for the last job could land on the job now open. A job that is cut leaves the list, also when
  it came from an invoice.
- **Prep:** a line that somebody typed into the measurements with a plain x ("x 2") is counted. A problem report whose
  email could not be sent says so.
- **Estimates:** measurements added to a lead are what you were shown, and go there once. An estimate made from a lead
  belongs to that lead, also when two leads have the same name. The first look for accepted estimates no longer
  announces old ones.
- **Estimates:** an estimate that was deleted in the billing system is not marked accepted there, and nobody is told
  to follow up one that was deleted or accepted there.
- **Estimates:** a change that waited for you is not written over a newer one somebody saved meanwhile, also without a
  billing system, and a reading pressed in two windows makes one estimate.
- **Estimates:** an estimate is emailed only to the address you were shown. When no answer comes to a press on Send,
  you are told that it may have gone.
- **Estimates:** one estimate gets one invoice, on this site or on the Document desk, also when a billing system is
  connected later, and none while two options of one line stand on it.
- **Estimates:** people who see no prices are sent no totals or amounts with a reading.
- **Estimates:** "Changes" lists every change, also those made in words, in the chat, or without a billing system.
  When the billing system refuses a change, that is said, with what to do. The same change can be made again after it
  was changed back, and a line that gets another name keeps the team's size and note.
- **Estimates:** taxes, discounts, and payments are exact at any sum, also in a currency whose sums have ten digits. A
  tax could come out below zero there.
- **Estimates:** what is approved, and sent, is what stands on the screen, also for an estimate that waited here since
  before this version. A line of yours that was taken off stays off, and an estimate keeps the closing sentence it has
  when you word it anew.
- **Document desk:** a document without an email address no longer holds up those behind it, and when you correct an
  address, the link sent to the old one stops working.
- **Commission:** "last quarter" or "May 2026" asked for in words is answered for those days, or refused; it was
  answered for this month. An item marked not commissionable earns nothing. A cost that goes by a size takes the size
  from the line.
- **Commission:** the invoice sheet can be read in the dark look, a customer without a company has a name, and the
  settings fit a phone.
- **Videos** play and can be wound forward on phones that ask for them in parts, and show a cover in the grid.
- **Nothing you typed is lost by a slip.** A window you wrote in asks "Close without saving?" before it goes, whether you
  tap beside it, press × or Escape, or go back. Back on a photo opened from a job closes the photo and not the job, and
  the first Back after a page was loaded again closes the app; it did nothing.
- **Sizes and names as you typed them:** what stood behind "<36" in a note, a question to the chat, a problem report, or
  Hours was cut off, "50%deposit" lost its "%de", and "&" in the words of an estimate came out as "&amp;" in the
  customer's name and lines.
- **Chat in German:** nouns ("Ihr Umsatz") were taken for made-up customers and cut out of an answer with an amount.
- **Chat:** an amount written before the word "in" ("$48,700 in commission") was not looked up in your records. It is.
- **Chat, with files:** what is worked out from a file is shown, with a note, instead of being held back; anything the
  answer says of your business is looked up in your records as before. A long file says when only its first part was read, a question about a file can search the web, a follow-up
  knows that the files are no longer there, and what the reading cost counts toward the budget. A PDF that holds only
  pictures is refused when your model cannot look at it, instead of being answered from nothing.
- **Audit Log:** a change of somebody's role or apps names who made it and whom it was for; it named the person it was
  done to. It stands on both people's lists. Its filter by kind of action works.
- **Roles:** somebody whose role was taken away first and who got another one later kept the apps of the old one.
- **Links that are over or were cut on their way** say so in words, on a page of their own: a pay link, a shared part of
  a document, and a shared document.
- **Privacy:** a street without its kind ("4 Sampleton near the school") is hidden from the Ai also before near, behind,
  past, around, across, and beside.
- **Goals:** the pace of a quarter goes by its own 90 to 92 days.
- **Home:** a later word of an app's name opens it too: "planner" and Enter opens Route Planner.
- **Schedule:** whole-day appointments reach Outlook through the company's Microsoft 365 connection.
- **Jobs:** a new time keeps the length a job was planned for; it became the usual two hours each time. A job whose
  visit was taken off the calendar gets a new one. The card shows the visit that was booked for its project instead of
  "Not scheduled", and a new time moves that visit; a second one was made beside it. Nobody ties an appointment of their
  own to a project in the place of a colleague's visit any more. Whoever did a job could move or clear a time the office had set, though the settings said otherwise.
- **Jobs:** a photo's note that says "Ann Sample's gate" names Ann Sample. An estimate line with accented capitals is
  known as sent. A text that is cut to fit no longer ends in half a letter, which a database refuses with all the rest.
- **Hours:** the reminder "You're still clocked in" reaches the crew once a time is set.
- **Stock:** words typed as a count are no longer a count of 0.
- **Home:** Personal Records count estimates and new customers. "Authorize FreshBooks" opens the sign-in and comes
  back. The contact card asks which customer you mean when several have the same name.
- **Estimates:** whoever may open an estimate and is on its visit today can open its gate code, as the rule there says.
- **Schedule:** a visit opened on a phone in another time zone moved by the difference when it was saved. Changing
  every day of a repeating visit no longer removes the days before it, and a day that was moved can be moved again or
  cancelled. Every message is shown, not only the first. "Off Friday" is a day off; it marked the person as free. Two
  people who move one visit are told of each other. Lengths and free times are right on the nights the clocks change.
- **Estimates:** a typed estimate lost its customer, and "1,200" became 200 and "2.5" became 2. Both are kept, the
  preview says the total and what it left out, "Upload photos" sends the photos, and "Convert" makes one invoice
  however often it is pressed. An opened estimate says whose it is, what it comes to, and prints.
- **Estimates:** when your price rounding changes a price that somebody asked for, both prices are named. Under "Edit
  lines" the total moves before you save, and quantities such as 1.125 are taken. New estimate keeps every line of a
  long estimate.
- **Estimates:** a line without a price no longer stops the whole estimate: type the price, or save without that line.
  What a typed estimate leaves out is named, with the way to add it.
- **Commission:** a pay plan that cannot pay says what it lacks, and an administrator can say whose sale an invoice is
  on the Review tab.
- **Commission:** a statement says when something a line holds has no cost to take off.
- **Commission:** a calculation with very many remarks was not kept under "Calculations". It is.
- **Projects and Estimates:** a name with an apostrophe is found however it is typed. A phone writes the curly one, and
  O'Brien typed there found nobody.
- **Projects:** a photo whose note names a couple as the Project does ("Nora & Owen Baker") is found as theirs, and is
  not put down to the house next door.
- **Receipts:** of several invoices none is ticked in advance; all were, so one tap made a receipt of all the others. A
  link that opens nothing yet says so.
- **Receipts:** an invoice uploaded as a PDF stays with its receipt on a server that can't turn a PDF into a picture
  (Imagick without Ghostscript). It was left out there.
- **Privacy View:** with PHP's JIT switched on, on PHP 8.2 and 8.3, a page for such an account could go on loading
  without an end. PHP ships with the JIT off.
- **Receipts:** after "New link" the PDF went on printing the old one for up to a day. Putting the link on an invoice
  keeps the invoice's date and tax details. Photos show on a site that has no https yet.
- **Agreements:** one approval puts the agreement's link on the estimate; it took two. An agreement can be made without
  lead times.
- **Invoices:** the office's email about a card payment says when it still has to be recorded in the billing system.
- **Invoices:** a payment whose message found the site busy or down was not written down. A short fault at the card
  service could close a pay page for a day, and a customer who pressed Cancel at the bank could be thanked. A webhook
  secret can be changed without losing messages.
- **Stock:** an item somebody has counted is counted, so low stock is told. An order can be tied to a stock item however
  fast it is opened.
- **Messages:** a message somebody else writes in the same moment is no longer passed over. Nothing is sent twice,
  without its picture, or drawn in the wrong conversation on a slow line, and what you type meanwhile stays. Words in
  angle brackets, such as an email address, stay. Corrections reach an open conversation. An administrator adds people
  to a channel from the channel, and somebody added after the installation is in #announcements.
- **Messages, for administrators:** the audit log's file has its rows; it was always empty. Whoever you take out of a
  channel stays out of it, also after an update.
- **Messages by email:** an email about a direct message could be refused by the mail service, because its reply
  address was longer than an address may be. It is short now, "Reply to this email" is offered only when an answer
  would arrive, and an email that was not taken is tried again. An answer is posted once, keeps its lines, and leaves
  the quoted email out, in several languages. An out-of-office message is no answer, one that the mail service calls
  forged is not posted, and whoever's answer could not be put in, or only in part, is told.
- **Messages, Media, Schedule, Home:** "Select" no longer changes the button "Add people", a channel's name has room
  on a phone, photos fill their tiles, the days of the week board are equally wide, and the top bar has the page's
  color.
- **Settings of Leads, Prep, the Route Planner, the chat, Jobs, and Estimates:** a typed line that cannot be read is
  named after saving, with an example, and the others stay. It was dropped without a word, and in Estimates one wrong
  location name emptied the list.
- **Inbox:** an email whose subject or preview was cut inside a letter, as in Japanese or with an emoji, never showed,
  and two emails whose ids at Microsoft differ only in a capital letter were taken for one. Both kinds show now, and
  events of connected calendars are told apart the same way. New mail looks unread, an unfinished email survives
  opening another one, Sent says whom each email went to, and an email that may have gone says "check Sent" and not
  "try again".
- **Inbox:** an email that the mail service did not hand over once was missing until much later, or for good. It is
  asked for again with the next look.
- **Knowledge:** the upload form shows its title and buttons, a document the Ai could not read stays in the list, says
  why, and can be read again, the search finds parts of words and the document's own text, older documents can be
  reached, scans, pictures, and workbooks are read properly, and the "Price source" switch says what is so. A price
  list read again is never answered from the old one, and keeps its rows and prices. A reading that fails or is cut
  off no longer loses what was known, nor writes over what a person changed meanwhile, and a long document is read in
  several steps.
- **Leads:** a salesperson sees every lead that is theirs, and a search that got stuck frees only its own lock.
- **Surveys:** a customer relationship manager that does not answer no longer turns "Satisfied" back into "Not
  contacted".
- **Surveys:** a name is found whichever apostrophe it is written with.
- **Jobs:** a job made from an estimate brings the customer's address and phone. Photos taken during a visit are found,
  and Today and Tomorrow are the job's own days.
- **Jobs:** My next and "On the way" go by the clock of the place of work, also on a phone in another time zone.
- **Prep:** a lead that the customer relationship manager did not move is no longer called moved. A piece that is too
  long is named, a cut sheet prints on one page, and the note on a lead names every size.
- **Doorhangers:** a state that is written out is kept whole in addresses, an address that a walk left out is no longer
  called likely, and the list of walks no longer sends every GPS track.
- **Route Planner:** times are the phone's, not UTC.
- **Camera and Media:** a HEIC photo that was cut short froze the page for good. It is refused, with a reason, and the
  others go on. A photo is named after the time it was taken.
- **Sketch:** full screen opened every new drawing read-only, without Save. The bin can be undone, a tap leaves a dot,
  and Delete asks first. A sketch that could not be saved says what to do, and whether it is kept.
- **Back** on a photo in Media, a full-screen sketch, or a full-screen chart returns to the app, not to Home.
- **Dot Plot** starts. It looked for its screen before Home had drawn it, so no button did anything.
- **Charts:** only the newest answer is drawn on a slow line, dates typed by hand wait for the whole year, deleting a
  chart asks first, and a follow-up question changes everything its words say, or says what it kept.
- **Chat:** schedule, availability, stock, territories, and the month's counts are answered in words; most answered "I
  couldn't check". "When is Priya busy?" is answered for Priya, not for whoever asks. Confirm says line by line what
  would be done, and does just that: prices and quantities written as text ("$1,250.00", "-$50.00", "2 1/2") are read
  in your own number format, and one that cannot be read, or stands there twice, is asked about. New chat works while
  an answer is being written, and an answer that ran out of room says so.
- **Ai Workspace:** a closed page no longer blocks the next question for minutes.
- **Security Monitor:** no false alarms about Zorderz's own code on a new site.
- **Business Profile and settings:** a mistyped email, web address, or time zone no longer wipes the one that was
  stored. Settings pages say that they saved, or which line they did not keep and why.
- **Audit Log** (User Management): it names the action, its detail, the app, and the person again, and "to" includes
  that day.
- **Identity Packs:** a postal code keeps its leading zero, lists and maps may go over several lines, and a value the
  Business Profile's form would refuse is named and not stored.
- **Deleting a person:** WordPress's page said "no content" even with open jobs. It lists what is still open on them,
  and screens then say "Someone who left".
- **The shared device** shows no tile and no button that opens nothing.
- **Typed words:** a "<" in a note no longer turns the rest of it into HTML codes, and an apostrophe gets no
  backslash. A bug report that was not sent waits. What you tell the Ai about your own way of writing lost its line
  breaks, and a quote mark in it lost everything; a bug report lost its details in the same way.
- **Speed:** a page asks the database far less: 5 statements before the first app starts, where it was 85, and a third
  as many for Home. Jobs, Territories, Team Roles, the Inbox's search, and Company Data no longer slow down with the
  number of people, photos, and jobs. An update that was stopped in the middle can always be finished.
- **Object caches:** WordPress mixes up two ways of asking for a site's accounts, so on a host with an object cache a
  background job could see one account, or none. Zorderz keeps them apart.
- **More servers:** Zorderz runs where PHP lacks mbstring, ctype, DOM, or GD, where the host switched set_time_limit()
  off, on Alpine Linux, and without warnings on PHP 8.5. With WordPress in a sub-folder, shared documents open for
  customers, and the update notice, the sign-in's return, and Demo Mode work. With "Plain" permalinks, wp-admin says
  that customers' links do not open.
- **A staging copy:** Leads' lookups of many people at once went to the customer relationship manager past the guard
  that keeps a copy of the site silent. They stay in now.
- **IIS servers:** Knowledge renamed the file that closes its documents folder. The file keeps its name, and one that
  was renamed is written again.
- **Messages on screen** ("Saved", Undo, errors) are visible with Reduce Motion on. Pressing Enter on an empty ask bar
  no longer repeats the last action.
- **Light mode:** Prep's warnings can be read.
- **Light and dark mode:** words for "went well", "went wrong", and "waiting" can be read in every app.
- **Dark mode:** the columns of Team Roles, the Ask button of Dot Plot, the empty bars in Hours, and the tiles and
  buttons of Stock could not be read, or stood out white; Doorhangers and Territories kept light patches. Every app's
  text was measured against what is behind it in the light, dark, and sunlight modes.
- **Updates:** an update no longer changes table columns that are right already, and no longer builds the search
  indexes of the mailbox and Knowledge again, so a large site updates faster.
- **Long names** with accents or in other scripts are shortened between two letters, so property lots, filed photos,
  and Prep's purposes are saved.
- **Contact cards:** directions open in the business's own map service.
- **Privacy View:** the band at the foot of the page no longer covers a sheet's last button, the navigation, or the
  end of an app, and it can be read in every theme. The business's own logo is drawn whatever its file is called.
- **Photos** sent after the app was closed keep their job, their place's accuracy, and what they were taken for. A
  server with no upload limit takes photos again.
- **Media:** the selected type chip can be read in dark mode, and "Load more" no longer stops early. A photo that was
  not added says why, under its name.
- **Schedule:** a team visit no longer turns private after the next sync with its owner's mailbox: a change made in
  Outlook moves it, and its title, notes, and people stay. Long notes are no longer cut off, and a colleague's visits
  no longer take up your free time. A job opened in the calendar's editor is filled in and linked. The calendar can be
  read in the light theme.
- **Jobs:** a visit deleted in the calendar no longer keeps its Project from being booked again. A quote with no job
  yet shows its customer and address in Projects. Lines of an estimate that only say where the work is are not sent as
  jobs. Opening a Project from another app works while Projects is open.
- **Surveys:** the screen starts when it is opened from the home screen; its counts stayed empty and its buttons did
  nothing. The do-not-survey tag works, and a customer excluded by hand stays out for good. A list that could not be
  read is no longer reported as "Batch done".
- **Surveys:** a customer with very long details no longer gets a new lead with every batch, and an older date column
  is removed only after its values were copied.
- **Leads:** background searches find leads, leads can be assigned from the app, and a lead is made in the customer
  relationship manager once and linked to the right customer. The page in wp-admin follows a running search again, and
  a refusal says why instead of a number. Amounts and dates follow the business's currency and locale.
- **Leads:** when the customer relationship manager answered with a web page, with nothing, or with an empty lead,
  reading its status marked every lead as deleted and offered the customers again. Leads now stay as they were, and
  notes that could not be read do not empty the ones kept here. If that ever happened to you, read the status once
  more: it sets each lead right.
- **Leads:** the audit log says who ran, deleted, or sent a search, and leaves out a filter that was typed. A page
  from the billing system that is not its list is no longer read as "no invoices".
- **Schedule:** a visit that was booked or moved but could not be read back no longer looks like a failure. It asks
  you to look at the week first, so nobody books twice, and a message says what became of a visit whose sheet was
  closed too soon. A visit of somebody who has left stays on the week. On a phone, Back closes the open editor or
  question, not the Schedule. Small text can be read in light and dark mode.
- **Leads:** when a search stops, the reason is said in plain words, with what to do.
- **Leads** no longer waits forever for a list that a person may not see, and the shared device says why it shows no
  leads. **Surveys** shows people who may not see its customers their own tasks.
- **Stock:** "Auto-deduct from billed jobs" never took anything off the shelf with FreshBooks connected. It reads
  every page of the paid, partly paid, and auto-paid invoices now, says when it could not, and puts the shelf right
  when an invoice is changed or deleted.
- **Prep:** when measurements were added to a lead more than once, the newest now counts; a job was cut from the
  earliest. A piece taken off the order is not planned. A line with a price no longer runs into the next. "Debug" no
  longer starts the cut plan. When the server gives up on a long read, the screen says so.
- **Receipts:** get their private link again. An invoice number with letters or dashes is found, and two invoices that
  share their digits never share a page. A receipt is made only from an invoice the billing system confirms at that
  moment. "Which house?" has a button for each house and can be answered again. The screen can be read in every theme
  and fits a phone.
- **Estimates and FreshBooks:** a new estimate went out without its customer, date, lines, and prices. It is sent
  whole now, to the customer with that email address or a new one. A change made in the app no longer takes off
  taxes, lines, or notes the office added there, and is not written over a change made there meanwhile.
- **Estimates:** two people who saved at the same moment could get the same number, and a priced estimate could be
  changed to nothing by mistake. A business outside the United States is no longer held to a limit on
  deposits that is not its own, and its own limit reads its own currency. A size keeps all its figures when prices are taken out of a
  note. The company's postal code is on its papers, and the document sheet can be read in dark mode.
- **Estimates:** a save whose request ended half way is finished whole, with its CRM lead, its photos, and its
  Project.
- **Invoices:** a pay link on a FreshBooks invoice no longer removes its lines, total, and date. Cards are charged the
  amount on the page in every currency; yen and won were charged 100 times over, dinars a tenth. A customer with the
  pay page open twice pays once, and you are told by email if a second payment comes in all the same. Pressing Refund
  twice gives the money back once.
- **Charts:** an invoice opened from a chart names the business's own currency.
- **When the billing system is down for maintenance,** its notice page is a failed read everywhere, never "no
  invoices", "$0", or "no such invoice", and the hourly copy no longer calls itself up to date after one. A list that
  breaks off half way is a failed read too, so nobody's pay is short by a page.
- **Commission:** a date that is not a date is refused, not answered for this month. "N units across M jobs" counts
  only jobs with a unit.
- **Chat:** "May" is read as the month. The stored copy no longer claims to be complete up to a later time than it is,
  and right figures from it are not marked as unverified. An answer in which the Ai broke a code names the customer
  again. An account in Privacy View sees why a message was refused.
- **The copies of the billing system:** one invoice that cannot be read no longer holds up the others that this site
  changed. The copy, Commission's, and Charts stayed old for up to three days.
- **Team Roles** reads its page again each time it is opened.
- **Doorhangers** no longer sends people to the wrong page for the CRM login and the Ai key: both are typed on Zorderz
  → Credentials.
- **Doorhangers:** without a regional map, walks are planned corner to corner on the open street map too. A house
  under your own position can be tapped, and two quick taps no longer zoom the map.
- **Route Planner:** pressing twice, or losing the signal, no longer makes a route twice, and a route whose day has
  gone by is refused. The page can be read in dark mode.
- **Company Data:** jobs were missing from the file, and so were the papers in the apps' own folders and the marks on
  photos.
- **Company Data:** a photo or a receipt whose number a page of the new site already had was left out without a word.
  The trial run and the import say so now, and an empty draft, which WordPress makes each time somebody opens "Add
  Post", makes way.
- **Guided tour:** it names the buttons of Estimates as they are called now, and closes the new estimate before it
  points at "Send as job", which stood behind it.
- **Identity Packs:** one-line lists and maps are read as written, with commas in quotes and lists inside, and a list
  item in quotes may hold a colon.
- **Messages:** old shares of documents are cleaned up daily.
- **Messages:** a program that posts a message gets its number back, not always 1, and a backslash in the text is
  kept. The words of Messages can be translated; none could be. So can more words of Knowledge, Inbox, Team Goals, and
  an opened Project.
- **Charts:** a saved chart that uses a place or a fact Charts does not know says so in plain words. Charts' invoices
  print the country only for a customer abroad.
- **Document desk:** a second invoice of an estimate that has one on the desk already was saved without a question.
  Back of the browser or the phone closes the desk over an estimate, not the app. Whether an older estimate may be sent
  again goes by the latest word of the billing system on its price: one that was changed there is not sent at the old
  price, and one that you changed in the app is no longer called out of date.
- **Chat, "Find a provider":** a list that was made without a look on the web is thrown away and does not count. A
  budget that is used up is said as that, not as "try again in a minute", and the search counts toward the person's
  daily Ai allowance.
- **Messages:** where no billing system is connected, the message box no longer offers "#number for an estimate", and
  a number such as "locker #1204" stays text. It became a document that could not be found.
- **Knowledge:** a document no Ai has read (none is set up, or it did not answer) is found by the words in its own
  text too; only its title and what you wrote about it were looked through. For a document uploaded before, press
  Re-index once.
- **Knowledge, Email-In:** the mailbox stood still after ten unread emails when the Azure app may only read mail, and
  said nothing. The site keeps its own list of what it has handled now, the permission to read is enough, and the last
  check always says something. The settings page lists what could not be taken in, and why.
- **After a customer presses Approve or signs,** the page is asked for under an address of its own, so that the answer
  is the page as it is now. Some hosts keep pages for visitors for some minutes, whatever the page says, and showed the
  one from before the press. Tools → Zorderz Integration Health looks for such copies, from your browser, and names the
  addresses to ask your host about.
- **Knowledge, Email-In: whatever of an email is not filed, its sender hears of it:** a file of a kind that is not
  taken, more than ten files, an email inside the email, a link, or words behind the 300,000th character. So does
  somebody whose file could not be read (an old .xls or .doc), whose `[private]` file lies in Knowledge already for
  everybody or for administrators only, or whose email is Private, which had no answer at all.
- **Knowledge, Email-In:** a PDF that a mail program calls "octet-stream" was filed and never read, and a photo or a
  PDF that it marks as inside the text was left out. An email that Microsoft does not give whole waits for a day and
  holds up no other one, and its files are filed together with it. The same email sent again an hour later was a
  second document; one that the Ai could not read is read once more instead. If somebody's mailbox forwards
  everything, the site's own answers were filed and answered in a circle.
- **Media:** a photo you just took, or a sketch you just saved, is in the list when you open Media. It was missing
  until the page was loaded again.
- **First install:** the one upload could end with "The plugin does not have a valid header" and the apps turned off,
  when WordPress had read its list of plugins earlier in the same page load.
- **Sites on SQLite:** the Schedule showed no visits and got no new tables with an update, Hours could not start a
  clock, Media's "Shared with me" was always empty, and a lead search that died never ended. The questions behind them
  are now worded so that MySQL, MariaDB, and SQLite all read them, and SQLite has the named locks that the others have.
- **Estimates typed without an Ai:** "hang 2 shelves $45 each" was one shelf at $45, and nothing said so. The estimate
  now says that the number was not used, and how to type it ("2 shelves hung $45 each").
- **Invoice and estimate numbers in your own pattern:** the desk can number invoices "2026/0001" or "RE 2026.14", and
  a billing system lets you type any number, but most apps and the Charts hub took only letters, digits, and hyphens,
  or only the digits. Such invoices were left out of the charts, could not be opened from Estimates or the chat, and
  "INV-1042" could open document 1042. One rule for all of them now (`ZDZ_Doc_Number`): letters and digits of any
  language, with spaces, dots, slashes, underscores, and the like between them, up to 40 characters. A typed "open
  estimate 2026-0042" no longer opens estimate 2026. A Charts hub before 2.2.0 cannot read such numbers: those
  invoices wait on the site until the hub is updated, and the settings page says how many.
- **A site that was moved to another host,** or whose database server was updated, can have tables of one collation
  and connections of another. The database then refused to compare the two, and the Projects list was empty for
  everybody but managers. New tables now get the collation of the Zorderz tables that are there, and no statement
  depends on the connection's any more.
- **Estimates, when one is changed:** a tax set in the billing system stays on its line, also when the line gets
  another name, and whoever saves is told when nobody can tell which line it belongs to. A tax the office took off
  stays off after an outage. The team's notes and sizes stay on their lines, and the lines you put on every estimate
  stay as they stand on it. A line without a name, or with a price alone, stays, and a new price without words is
  refused. Two people at one estimate no longer write over each other. When the billing system gives no answer,
  Estimates looks for the change before it says anything, and makes nothing twice. The look at the billing system
  twice a day reads each estimate; until now it read a list in its place and changed nothing.
- **Half pieces** stay half pieces in Leads, on receipts read from a picture, on supplier orders, and under "Add
  measurements".

### Charts hub
Optional, and separate from the site. Every new part is off until the hub's settings file turns it on.
- **Totals only,** for the level "Aggregate figures": jobs, customers, units, revenue, and average job over whole
  months. A group of fewer than five customers never has a figure, and every refusal is the same sentence.
- **Reading for the apps,** with the local model on your own computer: when a note matters, the numbers on a photo of
  handwritten measurements, names and streets in free text, and what a photo shows. Nothing that is read is kept.
- **A second opinion from your own photos:** sort photos of your products into a folder for each kind and run `python
  -m zorderz_hub see learn` on a Mac. The hub then turns a photo that stands on its side, compares it with yours, and
  lets the model look again where the two disagree. It is used only when it names at least as many of your own photos
  right as the model alone. It can also count slats, boards, or rungs to suggest a size from your list. It keeps
  numbers, labels, and a small copy of each photo, on that computer only.
- **Private streets:** how many customers live on one ("few" under five), and gate codes from your own invoices,
  sealed for the website.
- **What a street is like to walk:** hills each way, schools, places of worship, shopping, and sidewalks, from the
  region's public layers.
- **A mail archive:** one person's exported mailbox, kept, searched, and answered from on the hub computer only.
- **Your own way of writing:** `currency_sign` and `number_format` for the hub's sentences and the questions typed to
  it, and `billing_csv` for a file that does not show how it writes amounts and dates. What cannot be read is counted
  and said.
- **Counting as the website counts:** numbers in a line's words, headings, and lists of several items are read by the
  same rule, and a chart of units says how many lines wait for a person. Your own number words and describing words go
  in the pack (`charts:`, `counting:`).
- **Questions:** a word can mean different things by the words beside it, as your pack's `terms.yml` says. "Unique
  customers" and "in our service area" are read as asked. A filter with nothing left to filter no longer fails.
- The hub names an entry of `terms.yml` it cannot use in its log, and answers a request that is too large.

### Gateways
Optional, new, and never part of the theme or apps zips: `zorderz-gateway-<version>.zip`, with a guide in
`gateway/README.md`. Both run in the business's own Cloudflare account.
- **The documents gateway** keeps the Document desk's estimates, invoices, and payments. It never has the key that
  opens a customer's details.
- **The media gateway** takes 3D photos, videos, and scans up to 4 GB straight from the phone and seals each under its
  own key.
- **The media mirror** keeps a copy on a computer you own and opens it without the cloud. A key maker is included.
- Before you ever put the documents database back to an earlier time, read `gateway/docs-gate/RESTORE.md`.

### Known limits
- **Databases:** installed and used on one real site before this release (WordPress 7.2, PHP 8.4, nginx, MySQL 8.4).
  The automatic tests of the tables and statements, with an update from 2.1.2, ran on MySQL 8.0, MariaDB 10.11, and
  SQLite. Update a staging site first.
- **Outside services** (billing, cards, customer relationship manager, mail, Ai) were stand-ins in every test, and no
  phone was used.
- **Receipts and Commission** read sold work from the billing system. A business that makes its estimates and invoices
  in the Document desk alone cannot make a receipt or work out commission yet.
- **The rule for stored files** was tried against a small server that applies the printed lines, and its check on a
  real nginx with the rule off. It was not switched on on a real Apache, LiteSpeed, or nginx, nor behind a CDN. Try it
  on a staging site first.
- **Languages:** the words of several page scripts (the Route Planner's, Leads', and Media's among them), the
  totals-only answers in Charts and the chat, and the hub's own sentences are in English only and cannot be translated
  yet.
- **Two invoices for one order:** where nothing on the second one says so ("7 table lamps" on both), or where both
  carry the quantity 7 or "(7)" with a deposit and a balance beside it, the pieces count twice, as before.
- **Chat during an outage:** the reader that tells questions about pay from questions about sales knows English and
  Spanish. In another language, most sales questions wait too.
- **The mail archive** on the hub has no screen on the website.
- **Drawings on a photo** can be kept to yourself, shared with people you pick, or shown to the team, but not to a
  Project's people as a group.
- **Currencies without cents** still show them in a few places of Leads and the chat. Dinars and other currencies with
  three decimals are written with two.
- **"Last 3 months"** is counted back from today in the chat and in whole months in Charts. Both print the dates they
  used.
- **Who sold it:** on a site where nothing is set, Estimates writes no salesperson's code on what it sends to the
  billing system (the Document desk does), so Commission lists the sale under Review until somebody says whose it is.
  Give the line that says where the job is a name under Zorderz → Settings, and it carries the code; or let an invoice
  without a code count for the salesperson of its estimate, under Settings → Commission.
- **Hours:** somebody who clocks in during the second 1:00 to 2:00 of the night the clocks go back gets an hour too
  many. Correct it by hand.
- **Jobs** lists at most 500 jobs under Past.
- **Pictures** cannot be coded. A photo of an order or an uploaded invoice goes to the Ai as it is.
- **Messages:** "#1234" opens and shares a document only when its number is three to eight digits. "#2026/0014" stays
  text.

### For developers and Ai agents
- **New read verbs:** `clients.contacts` (contact details of up to 500 customers, for the office),
  `invoices.paid_recent`, `ledger.lead_customers`, `writing.voice_for`, `doorhangers.area_roads`, `jobs.sign_homes`,
  `routeplanner.gate_codes`, `charts.gated_customers`, `charts.walk_facts`. `commission.units` takes `kinds`,
  `date_basis`, and `also_paid`.
- **Class files of the apps:** load one with `zdz_app_file()` (`zorderz-apps/class-loader.php`), and run `php
  bin/class-files.php` after you add, rename, or remove one. A file that holds nothing but classes is then read when
  one of them is first used; any other is read at once. Ask `class_exists( 'A_Class' )`, not `class_exists( 'A_Class',
  false )`, which says "not used yet".
- `window.zdzWhenShown( element, load )`, from the theme, runs `load` once when the app's card is opened or comes near
  on Home, and at once where there is no card. A widget's first request belongs in it.
- **`ZDZ.ui.sheet()`** asks before typed words are thrown away. Call `saved()` when you kept them and leave their field
  standing, pass `saves: true` when all of it is kept anyway, and mark a look-up with `data-zdz-typed="no"`.
- **Asking an Ai:** use `ZDZ_LLM_Road::ask()`, which takes the router or the gateway and codes customer details on
  both, or `ZDZ_Core_LLM`. A service that is not under zero retention gets only words known to be harmless
  (`ZDZ_Plain_Words`); `system_company`, `checked`, `drop`, `sums`, and `plain` say what a call may add, and the
  filters `zdz_outside_ai_products` and `zdz_outside_ai_towns` name an app's own words. Do not call the gateway
  yourself: `ZDZ_Core_Poe` is the one place that does.
- **A visitor:** `zdz_visitors_may_see( false, 'pages' | 'files' | 'people', $item )` opens what a closed site keeps
  shut; it cannot close anything. A form that a person without an account fills in names its key on
  `zdz_steady_form_keys`.
- **Invoices:** `zic_payment_succeeded` fires only for a payment that is what was asked; any other fires
  `zic_payment_check`. `ZDZ_Invoice_Lines` writes a line onto a billing invoice and compares the rest.
- **The opened project:** a class `includes/parts/class-zjob-part-<name>.php` and a script `assets/js/part-<name>.js`
  add a part to it. Both are found by their names. A write the chat may do is a verb with a `preview`
  (`ZDZ_Capabilities`).
- **Whose time it is:** `ZSCH_Time_Ask` keeps the asks; a change that has to be asked for is refused with the code
  `zsch_must_ask`. `zsch_time_rule` ('ask', 'free', or 'office'), `zsch_visit_is_theirs`, `zsch_visit_is_for`,
  `zsch_visit_is_work`, `zsch_may_change_visit`, and `zsch_may_book_work` say what another app knows of a visit, and
  `zsch_visits_ahead` tells it which visits a list is about to ask about.
- **Company Data:** an app's own list, `apps/<app>/company-data.php` (filter `zdz_export_app_data`), says what stays;
  everything else under its names goes. A test fails until a new table, setting, or post type has been decided.
  `zdz_export_table_rows` and `zdz_export_table_count` still work.
- **Storing a photo or a paper:** `zdz_team_file_post()` makes a private item. A test fails when an upload does not,
  and `zdz_team_file_ids` names the files an app stored before.
- **Money:** `ZDZ_Business_Profile::read_number()` and `ZDZ.ui.readNumber()` read a typed amount, `minor_digits()` and
  `money_scale()` know each currency, and `ZDZ_Money_Text` finds amounts in a line of words. CSV files are written
  with `ZDZ_Csv`.
- **Privacy View:** an app opens itself with `zdz_privacy_view_net_actions`, `zdz_privacy_view_app_only`,
  `zdz_privacy_view_app_phrases`, `zdz_privacy_view_front_pages`, `zdz_privacy_view_page_apps`, and
  `zdz_privacy_view_askable`, and names links that open something on `zdz_privacy_view_secret_links`.
- **Photos:** ask `zdz_photo_provenance` and `zdz_photo_as_proof`. Open the camera for something of your own with `for
  { app, kind, ref }`, and hear about it on `zcam_photo_for`.
- **Other hooks:** `zdz_company_vehicles` and `zdz_person_can` for `vehicle:<key>`; six `zdz_prep_*` questions;
  `zdz_estimate_followups` and `zdz_estimate_followups_due`; `zdz_marketing_items` puts an app's own marketing beside
  the Projects; `data-zdz-schedule` on any button opens the booking sheet; `zest_desk_billing` connects another
  billing system; `zic_payment_repeated` tells of a second payment.
- **A dialog an app draws itself** takes Back with `ZDZ.ui.layer( onClose )` (`KIT-OF-PARTS-v1.md`).
- **Streaming:** a caller of `ZDZ_Core_LLM` may read an answer as it is written; ask `ZDZ_Core_LLM::STREAM_ROLES`.
- **Changed for code:** the page function `zdzDirectionsUrl()` is gone, use `zdzMapsUrl( address, { directions: true }
  )`. `zdz_survey_enrich_invoice` runs after the customer was looked up. `zic_payment_succeeded` has a third argument,
  what was paid. The option `zana_copy_first` set to `off` keeps the chat reading the billing system live, and
  `ZCC_INVOICE_COPY` set to `false` in wp-config.php keeps Commission's copy off.
- **Gone:** `ZEST_Nutshell::create_lead()` and the filter `zest_estimate_crm_lead` (`ZEST_Crm_Lead` does the work),
  `ZIC_DB::platform_fee_total_since()` and `get_payment_for_invoice()` (`platform_fees_since()`, `payments_for()`),
  and the way to a receipt by its street.
- **Filters that nothing used are gone:** `zdz_item_legacy_count_map`, `zdz_preview_proxy_available`,
  `zdz_ai_model_registry`, `zdz_compensation_card_fee_rate`, `zdz_compensation_pay_calendar`, and
  `zrcpt_enabled_modes`, and so are style classes that no page used (`.zdz-stepper`, `.zdz-status-chip`,
  `.zdz-label-secondary`, `.zdz-hscroll`, `.stat-pill`, `.bottom-sheet`, `.app-tile`, `.widget-card`).
  `zdz_street_grammar` takes the words written before a street's name under `first`.
- **Identity Packs:** all fifteen files are read, each in part. `zorderz/identity-packs/README.md` lists every key
  with a sample for each app.
- **Tests:** the page scripts, the hub, and the gateways have tests of their own, which CI runs too. The integration
  suite updates a 2.1.2 site in place and runs the apps' statements; its job runs on MariaDB and MySQL, with a
  connection whose collation differs from the tables'. Other tests hold the documents to the code: the number of apps,
  the links, and every key an Identity Pack can carry. In a statement, a number that is compared with a text is
  written with `CONCAT`, never with `CAST … AS CHAR` (`table-collation.php` says why).

### Install guide and AGENTS.md
- A release has four zips. The hub's and the gateway's are left out of a normal install.
- A table of the switches that stay off until the person turns them on, and what an agent never does for them.
- Moving a site: what the Company Data page asks and says now, and what to type in afterwards.
- What to do when WordPress says "The link you followed has expired" (the zip is larger than the server accepts).

### Versions
Theme and apps bundle 2.2.0, Charts hub 2.2.0, documents gateway 1.1.0, media gateway 1.0.0. New apps: Notes and Lessons.

---

## [2.1.2] - 2026-11-21

A small release from a test install by an Ai agent that had never seen Zorderz: adding the app to a phone's home
screen shows the business's name and icon, and the install guide finds the newest version even where an agent's
tools cannot reach GitHub's API. Install the theme first, then the apps.

### Upgrade notes
- Nothing to migrate. Upload both zips, the theme first, then the apps.

### Fixed
- **Adding the app to a home screen:** `/zdz-manifest.json` is served to everyone, signed in or not. Browsers fetch it
  without cookies, so behind the sign-in page a phone got that page instead of the business's name, colors and
  icons. The manifest holds only what a home screen shows.
- **Integration Health** says "app screens registered". The line counts screens, not apps, so it rarely equals the 30
  apps: some apps work in the background with no screen, and Jobs and Media have two.
- **Updating in place:** the apps' update work runs late on WordPress's `init`, as their first activation does. It ran
  before WordPress had set up its rewrite rules, so on every update Agreements' update work stopped with an error in
  the PHP log, no app's rewrite rules were refreshed, and (since 2.1.1) a "translation loading was triggered too early"
  notice was logged once. The manifest is also sent with a 200 status, which browsers require.

### Install guide and AGENTS.md
- **The version comes from the release tags** (`git ls-remote`), or GitHub's API where it answers, and is confirmed
  against the release marked Latest (`releases/latest/download/` answers only with that release's own files). The
  guide now says not to take the version from a page read with a fetch tool: a cached copy of the release page showed
  the test agent an older release as Latest, and it installed that one.
- **Download addresses** follow from the version, so the release page's asset list is not needed.
- **Uploading in a browser:** the theme zip is about 9 MB, and some tools that attach files stop at a few MB. Ask the
  person to choose the file; fetching it from GitHub inside the page cannot work.
- **Checks in a signed-in browser** send WordPress's REST nonce (`admin-ajax.php?action=rest-nonce`) instead of
  creating an Application Password. The roster check expects an object with a `people` list. The first REST check uses
  `?rest_route=/`, which answers before permalinks are set, and Site Health shows the versions.
- **The staging guard on a managed host:** wp-admin cannot edit `wp-config.php`, so the person adds the line, or makes
  the test site a Staging or Development environment, and no keys are entered until one of them is done.

### Versions
Theme and apps bundle 2.1.2. No app changed.

---

## [2.1.1] - 2026-11-21

A repair release. Three features that never switched on now work: the Home Screen answers "estimates for" a customer
with a card, and Estimates' billing view and the chat's document lookup include the billing system's stored invoices.
Charts in local mode stops answering with a server error, Exit Preview ends a person preview too, the bottom bar's
labels follow the site's language, the sample company loses its test leftovers, and on-screen text says "Ai".
WordPress 6.5 is now the minimum. Install the theme first, then the apps.

### Upgrade notes
- **WordPress 6.5 or newer** is now required (it was 6.0), in the theme and apps headers and every install document.
  Zorderz calls PHP's `array_is_list()`, which PHP 8.0 has only through WordPress 6.5's fallback, so on WordPress 6.0
  to 6.4 with PHP 8.0, saving the Business Profile or applying an Identity Pack stopped with a fatal error. Update
  WordPress before this release. PHP 8.0 or newer is unchanged.
- **The sample company** no longer carries the leftovers of an old data-portability test. A new load brings 6
  estimates, 7 invoices, 5 payments, 12 chats, 1 knowledge document, 7 images and no receipts (167 rows). The loader
  updates rows it already wrote but never deletes, so a site that loaded TestCo before keeps the old test rows; load
  the sample on a fresh test site to see the tidy one.
- **Release downloads:** the checksums file is `zorderz-<version>-checksums.txt` (2.1.0's was renamed to match).

### Fixed
- **Home Screen:** "estimates for" or "invoices for" a customer shows that customer's billing-system estimates and
  invoices in a card, through Estimates' own lookup and its rules on who sees what (the shared device gets names,
  numbers and statuses only). When the lookup finds none, the chat takes the question, as it always did: the check
  asked for a method Estimates never had, so the card never showed.
- **Estimates:** the billing view and the chat's document lookup include invoices (and estimates made elsewhere)
  from the chat's stored copy of the billing system, by that copy's own rules. They asked for the ledger table under
  the wrong class, so the stored copy was never read. Needs the billing system connected.
- **Chat:** a colleague's shared mailbox is searched through the inbox's consented, logged read, as before; a
  shortcut to a method the inbox never had is gone.
- **Charts:** with no hub set up (local mode), its calls answer 200 with `local: true` instead of 503, so hosts that
  alert on server errors stay quiet on every Home Screen load. A hub that is set up but unreachable still answers 503.
- **Exit Preview** ends a person preview as well as a role preview. Before, a person previewed earlier stayed in a
  cookie until the next preview link.
- **Bottom bar:** Jobs, Team, Schedule and Notices come from the site's translations (Chat already did), so on a
  translated site the bar and the guided tour use the same words.
- **Receipts:** the menu says "Receipts" and its labels are translatable. A new
  receipt is titled "Receipt · " and the address, and the link line it adds to an invoice is "Receipt - Link" (a
  document convention a pack can change); the link lines already on invoices are recognized. The
  note sent to the customer relationship manager with a receipt says "Receipt sent" over a clean divider line (the
  line was garbled characters).
- **Referral cases:** Chat offers its referrals button only to the admin tier and salespeople, the people Territories
  answers, so a field tech's Chat no longer asks on every load and gets a refusal.
- **PHP 8.1 and newer:** the hidden pages Receipts and Prep open in the app (and the Leads sign-in callback) register
  without a null parent, which logged deprecation notices on every admin page, and the two that render carry a
  title. A fresh install no longer logs "translation loading was triggered too early": the cron labels are translated
  only from `init` on, and the Leads write-back drain is scheduled on `init`.
- **"Ai" on screen:** about 125 labels, notices and progress lines in Leads, Knowledge, Prep, Estimates, Receipts,
  Stock, Surveys, Doorhangers and the Core settings say "Ai" instead of "AI". Server log lines are unchanged.
- **Sample company:** three "Stress Test" estimates (two of them reused EST-0004 and EST-0006), three "Stress Test
  Order" invoices, a $1.00 "test payment", three "Stress Test" chats, three "Stress Test" knowledge documents, three
  "Stress Test" receipts and a "1.5.0 roundtrip test" image are gone. The North Example High School order, saved
  before the catalog had prices, is priced from the catalog ($359.90), and the three job photos are titled "TestCo job
  photo 1" to "3".
- **Install guide and AGENTS.md:** the checksum step passes `--ignore-missing`, so leaving out the optional hub zip,
  as the guide says to, no longer fails the check. AGENTS.md mentions the guided tour the sample company offers.

### Versions
Theme and apps bundle 2.1.1.

---

## [2.1.0] - 2026-11-20

Deep research in the chat, an answer to one e-mail, the chat's records lookups, sign-in routes for when the sign-in
e-mail can't arrive, Privacy View that reads every request whole, internal orders in Prep, follow-ups in Estimates,
and Google reviews in Surveys. Load the sample company and the Home Screen offers a guided tour with one test job,
from the estimate to the invoice; everyone else on the team gets a tour of their own, about the apps their role uses.
Most new features are off until an administrator sets them up; "How you write" and
answering an e-mail work wherever the chat's Ai (and, for e-mail, the mailbox) already is. Install the theme first,
then the apps. The reference Charts hub has an update too (whole-word line search); it is optional.

### Upgrade notes
- **New tables** are made on first use: `zest_followups` (Estimates), `zana_research` and `zdz_step_jobs` (deep
  research). Prep's remakes table gains columns and an index on the first request after the update; existing remakes
  are unchanged.
- **Off until set up:** deep research (Zorderz → Deep research; it also needs a monthly Ai budget, a model, and the
  Anthropic workspace the Ai key comes from named under Zorderz → Credentials, so zero data retention can be checked),
  the chat's records lookups (Charts → Settings → "Assistant: records"), replies in a Privacy View account's Messages
  thread (a daily spending limit above 0, on Zorderz → Settings), Estimates for Privacy View accounts ("Look only"),
  the follow-up line on billing estimates (written on test customers only until it is set to On), automatic recording
  of Google reviews, the early Privacy View gate, and the app key.
- **Sign-in:** a code asked for before the upgrade no longer works; ask for a new one. A sign-in screen left open
  from before the upgrade asks to be reloaded. Existing login e-mail aliases become backup sign-in addresses,
  unchanged. Until an administrator presses "I manage sign-in routes", nobody can give a one-time code and
  administrators can still edit backup addresses on profiles. `zdz_magic_link_account_send_cap` is no longer read;
  `zdz_magic_link_ip_attempt_ceiling` now defaults to 60 (was 10) and `zdz_magic_link_global_miss_ceiling` to 1800
  (was 300), counting wrong six-digit codes only.
- **Privacy View:** an app that adds a read for a Privacy View account also names that read's fields on
  `zdz_privacy_view_ajax_keys` (none named, none allowed) and lists itself on `zdz_privacy_view_allowed_apps`. Chat
  actions with no handler are no longer allowed for such accounts. The early gate is off until an administrator
  installs it from Zorderz → Privacy View; where `wp-content/mu-plugins` cannot be written from wp-admin, copy the
  theme's `mu-plugin/0-zdz-privacy-view-gate.php` there by hand, and update it from the same page after a theme update.
- **E-mail replies:** on a site where Email and Ai are both set up, people can ask the chat to draft a reply. The one
  e-mail they pick is sent to the Ai provider, with customer details coded and zero retention; never from the shared
  device or a Privacy View account. Replying to HTML e-mail needs the PHP DOM extension; without it such e-mails are
  refused for replies.
- **Estimates:** an administrator account whose role the data permissions do not recognize now sees only its own
  estimates until "see others' data" is allowed for it.
- **Surveys:** notes that mention calling back or following up move from "follow up" to "needs attention". The
  hourly Google review check does nothing until Google Business Profile is connected. The built-in note words are
  general ones; a business adds the words of its own call notes (`voice.yml surveys.status_vocabulary` and
  `surveys.note_reading`).
- **Jobs:** until the kinds of work that are ordered from a supplier are named (settings, or `flows.yml`
  `steps.order.kinds`), every Project shows its order forms as before.
- **Hub:** whole-word line search needs the updated hub; an older hub keeps searching loosely and the chat is told to
  check each line.
- **Identity Packs** can now set: `profile.yml email.shared_outage_domains`; `rules.yml estimates.followup.billing_line`,
  `prep.internal_orders`, `surveys.google_reviews` and `research`; `costs.yml prep.material_cost_per_sq_in`;
  `document-conventions.yml estimate.followup`; `voice.yml surveys.status_vocabulary` and `surveys.note_reading`;
  `knowledge.yml addresses.street_end_words`; `profile.yml locale.currency_sign` and `locale.date_format`;
  `catalog.yml vocabulary.visit_words`; `rules.yml prep.side_convention`; `document-conventions.yml
  estimate.import_rules`; `mappings.yml messaging.video_embed_classes`.
- **Money and dates:** a business that names its currency but no sign now gets that currency's sign ("GBP" reads
  "£"), and one that sets no date format gets its language's ("en_GB" writes 19/11/2026). A US site reads as before.
- **Locale follows the country:** a business whose address (Contact → Address → Country) is outside the United
  States now gets its country's words for postal code and region, units, clock, number grouping, dates and, when it
  named no currency, currency. A business in the United States, or one that names no country on a site in US
  English, sees no change. Each is set under Business Profile → Locale or in `profile.yml locale` (`units`,
  `postcode_label`, `region_label`, `time_format`, `number_format`).
- **Messaging:** a video page pasted into a message keeps its chapter list when it uses the classes `zdz-video-embed`,
  `zdz-video-chapter`, `zdz-video-heading` and `zdz-video-title`, or the ones a business gives in its Identity Pack
  (`mappings.yml messaging.video_embed_classes`) or with the `zim_video_embed_classes` filter.
- **Scripts:** the Media details panel reads its page data from `window.ZDZMediaExif`, and Receipts' lookup from
  `window.zrcptLookupData`.
- **Ask bar:** its built-in list of words that are never read as a person's name holds general words. A business's
  own words for things go in `catalog.yml vocabulary.plain_words`.
- **Company Data:** a bundle that this version exports writes its logo addresses as `{uploads}/…`; restore it on
  this version or later.
- **From 2.0.0 or earlier:** update to 2.0.1 first, then to 2.1.0. 2.0.1 renames the older keys of bug reports'
  fields and chat attachments once; 2.1.0 no longer carries that step.
- **Colors:** a site that never set its own palette now shows Zorderz' indigo where the default color has changed; a
  palette set in Business Profile → Appearance is kept. Custom styles that put a fixed white on `var(--sys-brand)`
  should use `var(--sys-text-brand)`, which is the brand's darkest step in dark mode. The category colors (`--cat-*`)
  now start as their dashboard group's color; a business that relied on the earlier ones sets them under Appearance.

### Added
- **Deep research** in the chat, for administrator-level accounts with "Deep research queries". Ask for deep research,
  or press Go deeper under an answer: a plan appears, and nothing more is spent until you press Start (with the web, or
  your own data only). A card shows what it is doing and offers Stop; the answer then takes its place, with how it was
  researched and Keep going when it stopped on its time or cost. Facts found on the web are marked confirmed only when
  independent sites agree and the server has read them on each page. A web search never carries a coded customer, an
  e-mail address or a phone number. Limits: a round's time and cost, a whole run's, Ai calls a day for the site (20 to
  400; a run is not started with fewer than 20 left), runs and cost a day per person.
- **Core:** a guarded reader for one public web page (https only, public addresses only and re-checked on every
  redirect, size and time caps, no cookies or credentials, an allow and deny list that ships empty; it reads nothing on a
  server where cURL cannot speak TLS), and a step runner for long work with Stop and a watchdog.
- **Assistant: answer an e-mail from your own mailbox.** Under a list of your mail say "reply to #1", or "write a
  response to the latest email from Alex". The chat drafts the reply as an e-mail card to the sender; nothing is sent.
  Lists of received mail say how to answer one; their numbers belong to the chat that showed them, for two hours.
- **Assistant: records.** Once an administrator turns it on, the chat searches invoice lines by whole words and
  phrases and lists jobs, for people Charts lets see line items, then answers from those records. When the records do
  not settle a question it says what it found, what that kind of record can and cannot show, and where to look next.
  It notices a name written two ways in one message. Words that are too common to search on their own are set under
  Charts → Settings. Other apps can use the same lookups through the `charts.records` read verb.
- **Assistant: replies in Messages.** When the administrator chosen for Privacy View accounts writes in their thread
  with such an account, the assistant answers there as that account: it looks things up and drafts, and never carries
  anything out (an action comes back as a draft with a link to your own chat). One reply at a time per thread, at most
  twenty an hour, within a daily spending limit you set.
- **Assistant: "How you write".** Edit on the chat's draft cards (e-mail, direct message, channel post) for
  administrators; the chat learns short style rules from those edits and typed corrections, by who will read the
  draft. See, add, delete and clear them under "About you". Never on the shared device or for Privacy View.
- **Assistant: three answer rules.** A document that states facts for someone who will rely on it is checked against
  the records, never backdated, and ends with what to check before signing; claims say how they are known and are
  cited; a draft is written for its audience and says which one it assumed. Two blank fact entries: legal entities,
  registrations and licenses; and who signs.
- **Zorderz → Sign-in routes:** ways in when a person's sign-in e-mail can't reach them. One administrator manages
  them; the manager sets backup sign-in addresses, sees who has none and whose was never used, and can give a person a
  one-time code (eight digits, shown once, ten minutes, once, that account only). The manager may name one second
  issuer. Codes given, used or cancelled and repeated wrong codes are listed and sent to the manager's bell. The sign-in
  screen has "Email not arriving?". `ZDZ_SIGNIN_MANAGER` in wp-config.php names a manager when the one on the page can
  no longer manage. Filter `zdz_signin_issued_ttl`.
- **Zorderz → App key:** the site's own key, kept in `zdz-secrets.php` beside wp-config.php and apart from the WordPress
  salts. The page shows key ids only. Nothing uses the key in this version: until the file exists the page says "Not
  set up yet". Once set up, a notice and a Site Health item say when the key is missing, wrong, another site's, or the
  database was copied from another site. `bin/make-app-keys.php` (in the source code, not in the zips) makes one site's
  key on your own computer. For developers: `ZDZ_Keys::seal()`, `open()`, `mac()`, `verify_mac()`, and migration jobs.
- **Privacy View:** an optional early gate, a must-use file shipped with the theme, that checks every request from a
  Privacy View account before any plugin loads; Site Health reports on it. Apps declare look-only reads with
  `zdz_privacy_view_allowed_ajax`, `zdz_privacy_view_ajax_keys`, `zdz_privacy_view_allowed_rest` and
  `zdz_privacy_view_allowed_apps`; a site names its own sign-in routes, host headers and wp-login.php marker with
  `zdz_privacy_view_signin_rest`, `zdz_privacy_view_trigger_headers` and `zdz_privacy_view_login_keys`.
- **Estimates:** re-send an open estimate to its salesperson and record what they found out; "Recorded by mistake?" and
  "Sent by mistake?" take the last follow-up step back, including its billing line and CRM note; declined estimates
  fold into "Declined estimates" and can be reopened; Privacy View accounts can look at Estimates once an administrator
  turns it on (never change anything; no names, contact details, prices or typed words); an administrator's "Estimate
  customer link test".
- **Prep: internal orders,** for work the shop cuts for itself, with no customer and no billing document: what it is
  for, who it is for, the stock (sheets of a stated size, or a roll) and the pieces, with a reference code. Open orders
  sit at the top of the cut list for the people who may cut them. "Mark as cut", "Not cut yet" and hours. A year-end
  page with totals by purpose and a spreadsheet, for administrators. The cut planner can lay out a job on stock sheets.
- **Surveys:** once Google Business Profile is connected, new Google reviews are listed and matched to recently surveyed
  customers; nothing is recorded until a person presses Confirm or "Not them", unless an administrator turns on
  automatic recording. "Review e-mails already sent", where an administrator can send a request again.
- **Jobs:** an opened Project shows what its estimates say in words: the notes and what the salesperson wrote or said,
  whole (up to 60,000 characters), with amounts taken out and access codes cut. On a job whose kinds of work are all
  known and none is ordered from a supplier, the order panel is one line that opens the forms.

- **Guided tour.** Once the sample company, TestCo, is loaded, the Home Screen offers a click-through of the app in
  four parts: finding your way, one test job (an estimate, a job for one of TestCo's people, a time on the schedule,
  then the receipt and the invoice), your team, and making it yours. Each step marks its part of the screen and opens
  the app it talks about; Hide tucks the card into a corner while you work. Pause it and pick it up again from
  Settings → Guided tour or by typing "guided tour" in the Ask bar. Each person sees only the steps for apps they can
  open; kiosk screens, Demo Mode and Privacy View accounts never offer it. The "Load TestCo sample data" notice links
  straight to it (`?zdz_tour=start`). Sites can add or change steps with `zdz_tour_steps` and turn the tour off with
  `zdz_tour_available`.
- **A tour for each role.** Administrators get the sample tour; everyone else gets their own, on any site, written for
  them from the same rules their apps follow: their apps, what their role can do (a short list: whose estimates and
  jobs they see, whether they write priced estimates or stubs, send work as jobs and set its times, lead a crew, see
  the company's revenue or their own commission, what Chat answers for them), and that business settings, people,
  apps and prices are looked after by an administrator. Each app they have gets a step about the way they use it: a
  worker's On my way and Mark my part complete, a sender's Set time and close-out, a crew lead's crew, the shop's
  every-job view, Leads, Commission, Hours, Projects, Schedule, Messages and Chat, and a list of their other apps. The
  team tour only points and explains; nothing in it saves anything. Settings → Guided tour gives an administrator a
  switch that stops offering the team tours, and a link per role that previews its tour (View As; a preview is never
  saved and the switch does not hide it). A person's place is kept per tour, so a change of role starts the other one
  fresh. Sites can change the team tour with `zdz_tour_team_steps` and what it knows about a person with
  `zdz_tour_profile`; a step can ask for abilities with `needs` and `unless`, and show a short `list`.
### Changed
- **On-screen words:** the app's text no longer uses long dashes. Sentences take a full stop, colon, semicolon,
  comma or brackets instead, labels a middle dot, and an empty value shows a short dash. A Jobs list with nothing in
  it reads "Nothing here; you're all caught up". Messages' notification e-mails now use a line of hyphens as their
  divider; a reply to an older e-mail is still read as before. The Prep plan labels follow the same punctuation (only
  the words changed; no figure moved).
- **Privacy View** reads every request whole: an allowed action carries only its own fields, by its own method, with
  nothing more in its address or body and no file. The account keeps only its sign-in cookies. The keep-alive reply also
  carries its nonce under `nonce`.
- **Sign-in:** a code is entered with the e-mail it was asked for; the box takes six digits (e-mailed) or eight (given by
  a person). Wrong codes use up that code's own tries; the account is never locked. "Login Email Aliases" is now "Backup
  sign-in addresses", changed only by the manager once someone manages sign-in routes. The shared device and Privacy
  View accounts get no backup address and no one-time code, and a backup address one of them was given earlier no longer
  signs it in. After 50 wrong six-digit codes against one account's live codes in a day, no more codes are e-mailed to
  it until the day is over and the manager is told; a code given by a person still works (`zdz_signin_day_misses`
  tunes the number between 10 and 200). The server log names the account by number, never the address a code went to.
  On a multisite network, only a network administrator manages sign-in routes.
- **Assistant:** when an answer's data would cost more than one Ai call is allowed, it is asked once more with the
  data cut to fit and says so; when that cannot work it says to ask about a shorter period or a narrower question. A
  draft held by the chat can be edited before Send; what is sent is always the server's copy. Text put inside the data
  fence reads every spelling of the fence's words (any case, with spaces, underscores or dashes) as a quoted mark.
- **Estimates:** each estimate on a list is one box with its follow-up; the customer lookup shows at most two matches,
  the rest behind "More matches"; text boxes no longer make a phone zoom; notices about follow-ups name the estimate by
  number, never the customer.
- **Prep:** holding a job assignment no longer narrows what a person with Prep sees; a manager keeps the cut list when
  no CRM is set up; the "to cut" count includes open internal orders.
- **Surveys:** a customer already e-mailed is not e-mailed again, from any page or device, unless an administrator asks;
  leads closed as lost or cancelled are not e-mailed. A call note that says to send the review request is read in
  context. Customers nobody has handled show their call notes; Check reviews sits beside the sync button and one press
  runs to the end.
- **Jobs:** the Projects list uses the theme's text sizes and follows Larger text.
- **Route Planner:** the start-up read waits and asks again when the host turns it away for a moment (HTTP 429, 502 to
  504 and other gateway errors, a request that never arrived, or one slower than 30 seconds), keeping a Retry-After of
  up to 30 seconds. A start that still fails says why, offers Try again, and tries again when the app is opened, its
  card is redrawn or the device comes back online.
- **Name matching:** one name written inside another counts as a sound-alike only when it is a whole part of a
  double-barrelled name, or has four or more letters and at least two-thirds of the longer name's letters.
- **Dates:** the notes Surveys leaves in the CRM, the dates on its reviews panel and the Inbox audit table use the
  site's date and time formats (Settings → General).
- **Charts:** the chat's records lookups take addresses out of invoice lines for the street endings a region names in
  its Identity Pack (`knowledge.yml addresses.street_end_words`), as well as the common ones.
- **Charts:** a hub alert is e-mailed within the business's usual hours (`org.yml work_hours.default`; Monday to Friday,
  9 to 17, when none are set) unless alert hours were already saved in Charts' settings.
- The sample company no longer sets an Ai model; the site's own Ai settings decide. It now carries its logos (wide
  and square, each for light and dark surfaces) and shows Zorderz' default palette.
- **Company Data:** a bundle carries the Business Profile's logo addresses as `{uploads}/…`, so a bundle restored on
  another site shows its logos from that site's own uploads instead of pointing back at the old site.
- **Money and dates follow Business Profile → Locale** across the apps: the chat's answers, charts and assistant
  examples, Commission, Leads' spend range, Stock's values, the Inbox's sums, the estimate paper and the document card
  write the business's currency sign; the document card, the estimate paper, Estimates' stamps and follow-up lines, the
  admin dashboard and Knowledge write dates the business's way. For other code: `ZDZ_Business_Profile::sign()`,
  `::money()`, `::date_format()` and `::js_locale()`; `zdzData.currencySign` and `zdzData.locale` (on every admin
  page too); the kit's `ZDZ.ui.money()`, `.num()`, `.ymd()`, `.locale()` and `.sign()` (kit 1.8.0); filters
  `zdz_currency_sign` and `zdz_date_format_for`.
- **Locale:** Business Profile → Locale gains Language, Units, Numbers, Time and the words for postal code and region;
  each left blank follows the country, and the screen says what that gives. Dates written with the month's name come
  day first outside month-first countries, with the business's clock (Agreements, Hours, Receipts, Knowledge, Inbox,
  Jobs, Leads' notes and more). Sums everywhere are grouped the business's way, the chat's figure checks included.
  Route Planner's rain and wind, and Doorhangers' temperatures, distances and spoken directions, are metric for a
  metric business (their limits and readings are still kept in inches, mph and °F). The estimate import form and
  Charts name postal codes and regions the business's way; Route Planner's voice input listens in the business's
  language. Territories and Doorhangers' address tools still work with US ZIP codes, and Prep's cut lists measure in
  inches. For code: `ZDZ_Business_Profile::country()`, `::units()`, `::metric()`, `::postcode_label()`,
  `::region_label()`, `::time_format()`, `::number()`, `::date_text()`, `::temperature()` and `::rain()`;
  `zdzData.l10n`; the kit's `ZDZ.ui.units()`, `.postcodeLabel()`, `.regionLabel()`, `.temp()` and `.rain()`.
- **Invoices:** a new invoice's currency starts as the business's, and each invoice shows its own currency's sign,
  on the payment page too.
- **Privacy:** the customer-detail coder takes out streets with a region's own endings (`knowledge.yml
  addresses.street_end_words`) and streets written street word first; a business adds the words
  its visits go by after a customer's name ("the Example survey") in its Identity Pack (`catalog.yml
  vocabulary.visit_words`) or with the `zdz_private_job_words` filter. "Ask chat about this"
  reads the region's endings too.
- **Estimates:** the import reader's paperwork conventions use the business's initials style and money sign and can be
  replaced from the Identity Pack (`document-conventions.yml estimate.import_rules`) or with the
  `zest_import_paperwork_rules` filter; the estimate writer names the business's industry (Business Profile →
  Industry).
- **Prep:** a business states how it numbers a building's sides: Prep → Settings → "How sides are numbered", the
  Identity Pack's `rules.yml prep.side_convention`, or the `zprep_side_convention` filter.
- **Stock:** a supplier invoice's lines may be in metric units.
- **Scheduler:** more Windows time-zone names from a Microsoft calendar are understood.
- **Leads:** the longest lookback is labeled "All history".
- **Jobs:** with no catalog item to decide it, an estimate line is service work when it says repair, service or fix
  (the business's catalog decides first, through the Item Engine; code can decide with `zdz_job_classify_component`).
- **Colors:** Zorderz has its own default palette, an indigo brand ramp, checked for contrast in every display mode:
  white on the brand reads at 6:1 or better in light mode, and in dark mode a button filled with the brand takes the
  brand's darkest step for its text (5.7:1, and 10:1 on hover, where white read about 3:1 and 2:1). An app's color
  means its dashboard group everywhere: each app's own color, the ask bar's rows, the home number tiles and the Leads
  tile take their group's color from the color-blind-safe Okabe-Ito set, with a text color chosen to read on it, and
  "Needs a look" wears the reserved "needs you" color. Jobs' calendar entries take the Field group's color.
  Receipts' generator page, its e-mail button, the Surveys e-mail button and the browser's toolbar color follow the
  business's brand. Prep, Receipts and Jobs no longer carry accent colors of their own.
- **Home Screen:** the platform's own app icons (used until a business sets a square logo, and always for the
  Android adaptive icon) show a white Z mark on the indigo; the iPhone Home Screen title and the sign-in hand-off page
  use the business's name.

### Fixed
- **Roles:** a new Salesperson's default apps named Leads by an old id, and a new Operator's named Surveys by an old
  id, so neither tile appeared; both now use the apps' ids, and View As shows them too.
- **Guided tour:** in Settings, a paused tour's two buttons now wrap inside the row on a phone instead of running past
  its edge.
- **Jobs:** a job's schedule "Edit" button and its CRM lead link were drawn white on the white card.
- **Sign-in:** two people who asked for a code at the same moment could be given the same six digits. Codes are now
  kept per account and checked against the e-mail.
- **Privacy View** now hides an e-mail, phone or name written %-encoded in a link, a billing customer id in a sentence,
  a team member's initials in a sentence and a one-word display name; Messages' edit, delete, select and swipe controls
  are not drawn for the account; a long-open page no longer loses its REST nonce.
- **Prep:** the cut planner could leave a piece off its sheets without a warning; every piece is now laid out or named
  "NOT ON ANY SHEET". A width or height of 0 stopped the plan, and a negative size dropped pieces silently; both are now
  asked for as missing dimensions.
- **Estimates:** an e-mail address dictated or pasted with punctuation around it is kept, and the billing system, the
  CRM lead and the app's own record get the same address. An administrator limited to their own data now sees only
  their own estimates.
- **Surveys:** the widget was hard to read in dark mode; a review check counted customers the review site did not answer
  for as checked.
- **Jobs:** several Project labels were hard or impossible to read in the light and sunlight modes; opening a Project
  no longer leaves the list on screen under it. On MySQL and MariaDB the Projects ranking table was never made (one of
  its column names is a reserved word there), so the Queue came up empty; it is made on the first request after the
  update.
- **E-mail in the chat:** invisible characters are removed from a mail line before its links and markers are made
  safe, and brackets written as `%5B` or `&#91;` are made safe too. A draft card that cannot be built no longer stops
  the rest of an answer from drawing.
- **Hub:** line search no longer fails when the filters or dates select no lines, or when a line has no text. Data that
  contains the data fence's own words can no longer end the fence early.
- **Assistant:** a checked answer writes money with the currency sign set in the Business Profile, not always "$".
- **Prep:** the cut plan's margin label shows the margin the plan used (the page's own, or the Prep setting), not
  always ½".
- **Privacy View:** a number followed by a metric unit or "euros" ("1200 m2", "2500 kg") is read as a size or an amount,
  not a customer id.
- **Doorhangers:** clearing the area summaries now clears their expiry entries too.
- **Jobs:** the estimate bridge in the browser never took "fix" for service work.
- **Home:** the figures' "this month" and "today" checks no longer assume one time zone when an answer names none.
- **Estimates:** the estimate writer's description of the business never included its industry.
- **Fresh installs** (found installing on a managed host and opening every screen):
  - **Leads:** on a site with no leads to give an owner, a one-time owner fill-in ran again on every request and wrote
    a line to the PHP error log each time. It now finishes once.
  - **Media:** the shared photo table was made in its first-release shape, without the photo date and location
    columns, until the first photo was saved; the hourly Jobs location pass failed against it meanwhile. A new site
    gets today's table, and a site left with the older one is brought up to date on the next admin page.
  - **Scheduler:** its settings screen logged a PHP warning when WordPress's time zone is a UTC offset (a new site's
    "UTC+0").
  - **Commission:** the settings screen's built-in check wrote a made-up "no piece rate configured" line to the error
    log on every visit. Real ones are still logged.
  - **Tools → Zorderz Integration Health** names its checks in plain words.
  - **Home:** a figure's "as of" time is written in the business's own clock and language, like the figure itself.
- **Jobs:** an estimate never got its Project. Making one called a step that did not exist, so on a site with estimates
  every run of the Projects sweep, and every estimate-accepted notice, stopped with a PHP fatal error. A new test checks
  that every class calls only methods it has.
- **Scheduler and Ask bar on plain links:** on a site whose permalinks are still WordPress's plain ones, the calendar
  asked for its events and free times at an address with a second "?" and got nothing back, and the Ask bar's answers
  did the same. Both now join their query with "&" there. The Scheduler's keep-alive for a page left open also uses
  the site's own admin-ajax address.
- **Hub zip:** a build made after the hub's own tests had run packed pytest's cache folder (test names only). The build
  leaves it out.
- **Scheduler:** a time set on a job in Jobs shows on the calendar as soon as Schedule opens. Before, an open calendar
  could keep its earlier list for up to three minutes. Jobs tells other apps with a `zdz:schedule-changed` event.
- **Messages:** opened from the Home Screen, its channels and direct messages show at once; they could take ten
  seconds to appear.
- **Invoices:** the Home Screen panel's title could not be read in dark mode. The panel and its button take the theme's
  colors. Its stylesheet, and the Messages page's files, carry the file's time in their version, so an update is never
  served from a browser's cache.
- **Ask bar:** its rows fill the list's width and read from the left. A row's name sat in the middle above a longer
  description.

---

## [2.0.1] - 2026-11-07

A small release. Two stored names are renamed once on upgrade, and the bug report list works as intended. Install the theme first, then the apps. Nothing
to configure.

### Upgrade notes
- **Messages answers only under `zim/v1`.** Zorderz's own pages use it; an outside script that calls another path needs
  this one.
- **Two stored names are renamed once**, the first time the site loads after the upgrade: chat attachments (so they
  stay out of the Media Library and their links keep working) and bug reports (status, category, priority and
  captured details). Nothing to do.

### Fixed
- **Bug reports:** the admin list's Status and Category columns never appeared, and the edit screen's fields did not
  save, because both were hooked to the wrong post type. They now work.
- **Inbox** reads quantities in supplier e-mail with the business's own count nouns (the unit nouns of countable
  items in the Item Engine, plus any a site adds on the `zib_enrich_count_nouns` filter).

### Changed
- Code that nothing uses is removed, with its tests.
- Examples on screen: an example invoice number in Receipts, and e-mail addresses on `example.com`.

---

## [2.0.0] - 2026-11-06

A major release. Zorderz grows from 20 to 30 apps, gains a shared Ai router with customer-detail coding and spend
limits, a Credentials screen, a staging guard, and an optional self-hosted Charts hub (a third download). Install the
theme first, then the apps; the hub is optional and installs on a separate computer. Every new app and every Ai feature
is off or empty until an administrator sets it up: a fresh site sends nothing to an Ai provider until models, prices, a
monthly budget and a zero-retention workspace are set (Zorderz → Ai usage → Setup).

### Upgrade notes
- **Secrets move to Zorderz → Credentials.** The Ai gateway, CRM and billing secret fields leave Zorderz → Settings.
  Stored values carry over; set each service once on the new screen and retire the app copies when everything works.
- **Estimates are sent as approved.** An estimate can only be sent in the form that was approved; estimates approved
  before 2.0 must be approved again.
- **Receipt links need approval** once 2.0 is installed. Links created before the upgrade keep working.
- **Usage records consent is asked again** (notice version 2): the notice now states how long records are kept.
- **Phone notifications** reach only the known browser push services; a stored subscription to anything else is
  dropped and the person is asked to turn notifications on again.
- **Staging copies stay quiet.** A copy of the live site (recognized from WordPress' environment type, a listed host,
  or a changed address) holds e-mail, CRM and billing writes, Ai calls and hub calls.

### Added — platform
- **Credentials screen:** one key per service (Ai gateway, Anthropic, CRM, billing, Google calendar, Microsoft 365,
  Stripe, Google Business Profile, the vulnerability feed, the Charts hub), with undo, expiry dates and retiring old
  copies. Secrets are sealed at rest and never printed back into a page.
- **Ai router:** every Ai call goes through roles mapped to models an administrator chooses, with customer details
  coded before anything leaves the site, a zero-data-retention guard, spend booked before a call, a per-call ledger
  (numbers only), monthly budgets, fail-over rules and an Ai usage page.
- **Privacy:** a private-detail coder, a sealed vault for gate, lockbox and door codes (with a printed recovery code),
  Privacy View accounts that see only what is made safe for them, and "Ask chat about this" with private details removed.
- **Usage records** follow each person's consent, keep no IP address, and turn into daily totals after the retention
  period. Each person can see their own.
- **Alerts and phone notifications:** a bell, per-role alert categories, quiet hours (the person's, the business's, or
  overnight), and one phone-notification switch in Settings.
- **Home screen:** apps arranged in five colored groups, a "needs you" badge, apps that open as pages with Back and
  Pin to Home, and tiles that answer from each app's own counts.
- **Identity Pack:** one registry through which a business's pack fills every new setting — preview, apply, revert —
  including territories, team abilities, rules, connections (by reference only, never a secret) and the price book.
- **Price book** on top of the Item Engine; costs are visible to administrators only.
- **Verbs:** every app action is a registered verb with its tier and side effect; writes asked for in chat wait for a
  Confirm card that runs once.
- **Contact log, sign-in return to the page you asked for, drawings on photos, photo shares, Google Business Profile
  reviews (read-only).**

### Added — apps
- **Agreements:** the customer's online agreement with the right to cancel and its real deadline, signing behind an
  e-mailed code, a signed PDF, change orders, paper signing with a photo, and an append-only record. Ships two law
  packs: a national pack (the FTC Cooling-Off Rule, the default in the USA) and a California pack layered on it. The
  packs are not legal advice; the app starts in test mode and a business's lawyer should review its terms.
- **Team Roles** (who can sell, install or repair each item), **Territories** (who gets a new estimate or a won job, by
  zones and rules that run in shadow before they go live), **Hours** (clock in and out, time-sheet photos read as
  proposals a person confirms), **Doorhangers** and **Route Planner**, **Charts** (with the optional self-hosted hub),
  **Ai Workspace**, **Security Monitor** (update and vulnerability checks; the vulnerability feed is an optional
  connection).
- **Estimates:** deposit rule tied to the agreement pack, sale form, line options, two-person estimates, a Documents
  tab, batch re-assign with undo, customer lookup as you type.
- **Jobs and Projects:** a Projects hub, material orders with PO numbers on the supplier's own form, repairs, install
  dates that follow the calendar, "My next".
- **Prep and Receipts:** cut state, remakes, long runs, upcoming production; receipts sanitised at write, a strict
  content policy, approval before a link works, and a same-customer guard.
- **Assistant:** answers from a read-only copy of the billing system and CRM (home figures, quick answers, lead
  sources, money owed), mail questions through the Email app, "About you", app answers by rule, and a rebuilt chat.
- **Commission:** pay goes only to the person a sale or job is attributed to; unclear cases become review items; a
  locked month never changes; a private cost book.
- **Scheduler, Messaging, Surveys, Knowledge, Stock, Email, Leads, Media and Camera** updates (repeating appointments
  across time zones, notices held to quiet hours, private documents, incoming supplier orders, forwarded-lead alerts,
  drawing on photos).

### Security
- Web-push endpoints are limited to known push services; responses are never shown back.
- The activity log records the connecting address, not a client-supplied header.
- Every shared-device check uses the shared-device capability.
- Camera video uploads have a per-person quota and an hourly clean-up.
- The people search matches names only for non-administrators.
- Leads' billing sign-in has a signed, single-use state; the Invoices screen no longer prints stored secrets.
- Outbound requests to administrator-set addresses use WordPress' safe HTTP API.

### Removed
- The older Sketch Pad action names and the older chat-marker aliases that 1.10.2 kept for one release. A page left
  open from a 1.x build needs a reload.

### Changed
- Theme and apps bundle move to 2.0.0 in lockstep; the hub carries the same version.
- Unit tests grow from 43 to more than 1,300.

### Fixed
- The Email tile did nothing when tapped on a site where Email is not turned on. It now opens a note that says so,
  and tells an administrator where the connection goes and where Email is turned on.
- Tools → Zorderz Integration Health no longer reports a fresh install as failing: the billing check passes while the
  billing app is not connected, app discovery has no fixed count, and Messages' document cards pass with the Estimates
  document reader (the route it looked for is only the fallback).
- Commission's empty state and Leads' Nutshell sign-in error now point to Zorderz → Credentials instead of "settings".

---

## [1.10.2] - 2026-10-02

A security and repair release. It closes an administrator-escalation path in kiosk mode, removes credentials from the shipped sample company, hardens the login-code flow and the Company Data importer, and brings five broken features back to life. Install the theme first, then the apps. No configuration is required; one Inbox setting is new and off by default. **If you loaded the TestCo sample company on any site, read the first Security note.**

### Security
- **TestCo sample company no longer installs credentials.** The seed shipped in 1.8.0 through 1.10.1 carried a Web Push signing key, a switch that turned on a web-readable debug log, and password hashes for its 13 demo accounts (one with an administrator-level role). The seed is rebuilt without them, and the loader now gives every demo account its own random password, drops per-install state, refuses to overwrite accounts it did not create (the dry run reports this too), and defaults to a dry run. Reloading on a site that loaded the sample before 1.10.2 recognizes those demo accounts and gives each a new random password. *If you loaded the sample before 1.10.2:* reset the demo accounts' passwords (or delete them), delete the options `zim_vapid_private_pem`, `zim_vapid_public_b64` and `zim_vapid_created_at` so Team generates a fresh push keypair, turn off debug capture, and delete `wp-content/zorderz-debug.log` if it exists (the upgrade removes it).
- **Kiosk / Demo mode: a guest could become the administrator.** The demo `enter` route accepted a request already running as the kiosk account and overwrote the exit PIN, so the person holding the device could set their own PIN and exit into the administrator's session. Enter is now refused while a demo is active or from a switched request. A demo now applies only to the login session that started it, so the administrator's other devices stay administrator; the check fails closed, so missing or altered cookies on the kiosk device never lift it. A demo whose session has ended can be replaced instead of stranding the account, and wrong exit PINs are capped per day as well as per minute.
- **Login codes.** The six-digit code was written to the PHP error log; it no longer is. The start and send-code rate limits keyed on a forwarded header any client can set; they now key on the connecting address, the start limit is counted before the account lookup (so it no longer reveals which addresses have accounts), and one account can have at most three codes sent per ten minutes from any one address (ten in total). *Behind a reverse proxy or CDN* that does not pass the visitor's address as `REMOTE_ADDR`, every visitor now shares one rate-limit bucket; such a site should restore the real client address at the web server, or return a proxy-validated address from the `zdz_magic_link_rate_limit_ip` filter.
- **Company Data import.** The tables section accepted any table name, so a crafted bundle could write rows into WordPress' own options, users and user-meta tables. Import now accepts only Zorderz tables (the same rule export uses), only Zorderz post types, and never lets an attachment or post id overwrite a record of another type. Schema markers, migration flags, debug switches and the Web Push keypair no longer travel in either direction, and private-key options (`*_pem`, the Web Push key) are treated as secrets.
- **Self-registration.** The register page created a staff account (Field Tech) for anyone who posted the form, and only hid the form when registration was off. The server now refuses unless WordPress' "Anyone can register" is on, assigns WordPress' default role (never a role that can manage the site or users), requires a 12-character password, and limits attempts per address.
- **Profile save.** Saving your own WordPress profile wiped your app grants, and a staff member could post their own app grants and data-permission overrides. The Zorderz profile fields are now saved only by someone who can edit other users, with the section's nonce.
- **Jobs completion gate.** A job's creator, including a solo operator, could set their own job straight to Done, skipping the finish photos and the attestation record; finish-photo ids were never checked. The worker now always goes through "mark my part complete" and close-out or attestation, a manager's direct close is recorded as `manager_marked`, and only photos uploaded for that job count.
- **pdf.js upgraded from 3.11.174 to 6.3.289** (CVE-2024-4367, script execution from a crafted PDF). The Estimates PDF import and the Knowledge vault's browser-side extraction both use the vendored copy; the Knowledge vault previously fetched the old version from a CDN at runtime.
- **Leads** no longer disables TLS verification on its background relay, which carries the token that authorizes the background endpoints. Verification is on by default; a host with a self-signed loopback certificate can turn it off through WordPress' `https_local_ssl_verify` filter.
- **Debug capture** writes to a directory named from the site's salt, with deny rules, instead of the fixed public `wp-content/zorderz-debug.log`.

### Fixed
- **Sketch Pad, Camera and Media work again.** Their server hooks did not answer to the names their pages ask for, so every save, upload, list and delete failed and camera captures stayed in the offline queue. For one release both names are answered, so queued uploads still land.
- **Inbox mail client is reachable.** The folder list now falls back to Inbox and Sent when no folder index exists, so the message list opens. Compose, reply, forward and triage appear when the new *Sending & triage* setting is on (Settings, Zorderz Inbox) and the user has granted `Mail.Send` and `Mail.ReadWrite`; the server enforces the same rule. Nothing is ever sent automatically.
- **Settings, App Authorizations** reported every connection as "not connected" and its connect buttons failed with "plugin is not active". Status and the company Nutshell save now use the Core credential store; the FreshBooks button explains where the connection is made (in-dashboard authorization is not available yet).
- **Leads background batches reach the CRM.** The pipeline called two methods that did not exist, so no lead was created in the CRM and no batch summary was written. Test batches are never pushed. A fresh install now also gets the full Leads schema (the forward-to-team table and four columns) and the default permission set.
- **Safety floors only rise.** A filter could lower the Answer Authority thresholds, and a rule fragment could empty a safety rule's triggers or rewrite its title; both are now ignored and logged. The contact card disclosed full details when the asked name was merely a part of another person's; it now compares whole words, and the shared name matcher treats only an anchored prefix (or a known nickname) as the same first name.

### Changed
- Unit tests grow from 19 to 43, adding the import guard, the shipped seed, the safety floors, the AJAX action contract (every action a script posts must be registered), version lockstep, and the seven standalone test scripts, which now run in CI.
- Theme and apps bundle move to 1.10.2 in lockstep. `ZDZ_THEME_VER_FLOOR` and the apps fallback version are back in step with the headers.

---

## [1.10.1] - 2026-09-22

Comments and documentation. There is no functional change to the apps, and no database or configuration change for existing installs. Theme and apps move to 1.10.1 in lockstep, install the theme first.

---

## [1.10.0] - 2026-09-19

Platform-wide **soundalike name matching**. A customer whose name is heard or typed with a different-but-equivalent spelling is now found and offered as a suggestion across the apps, from one shared matcher — never auto-filled, never merged on sound alone. Install the theme first, then the apps. No configuration or database changes; every new path is guarded and degrades to the prior behavior when the matcher or a connector is absent.

### Added
- **Name matcher — a shared Core service (`ZDZ_Name_Match`).** A metaphone key plus a curated, general-English homophone/nickname map and typo tolerance, behind one `sounds_like()` / `name_score()` API. Suggestion-grade only. The shipped map holds general English names; a business's own confirmed spellings layer in from an Identity Pack via the `zdz_name_homophones_map` filter (empty by default).
- **Contact card — soundalike recall + a first-name precision gate.** The dashboard "get X's contact info" card now finds a client on file under a variant spelling, and — the privacy fix — a low-confidence match (a related surname but a divergent first name) is disclosed as **name and city only**, never the wrong person's phone, email, or address.
- **Receipts — soundalike client recall.** The receipt's by-name search widens to curated soundalike spellings when the literal search is thin; each candidate still passes the per-row same-customer verify.
- **Prep — soundalike de-dup, given-name gated.** The queue of jobs approved for cutting folds one customer that two sources spell differently into a single card, but only when a given name also agrees — it never merges two different people who merely sound alike.

### Changed
- **Login and registration follow the brand ramp.** The sign-in and register screens take their colors from the theme's `--ref-brand-*` reference ramp, with sensible fallbacks, so a business's own palette from its Identity Pack reskins them with no template edits. The standalone magic-link bridge view carries a matching base ramp and a `brand.ramp`-derived `theme-color`.

### Fixed
- **Messaging admin channel tools.** Create channel, Add member, Remove member, Export audit, and Reset cooldown were not saving; the handlers are reconnected and the tools work again.

### Notes
- Theme and apps bundle move to 1.10.0 in lockstep. Install the theme first.
- Everything is `class_exists`-guarded: an app running ahead of the theme keeps its prior behavior rather than failing.

---

## [1.9.0] - 2026-09-08

The Inbox becomes a full in-app **mail client**, plus field-app hardening. Install the theme first, then the apps. New database migrations run automatically (Inbox folders/read-state/read-view indexes); no configuration changes are required, and every new surface degrades cleanly when its connector or Identity Pack value is absent.

### Added
- **Inbox — the in-app mail client.** Read (folder/list browse + search, a sanitized HTML reading pane with remote images off by default, inline `cid:` images resolved to data URIs, and attachments), compose/reply/forward with recipient chips, and triage (mark-read, move) with an undo snackbar — all behind the owner gate. Sending observes a platform invariant, **INV-SEND: the system never auto-sends** — every send is a human who has read the message in the composer and confirmed it, over the `Mail.Send` scope only. Microsoft Graph is reached through the Core mailbox connector; the internal/external sender split reads the Business Profile domain (ships empty). Folder navigation surfaces the owner's tracked folders and degrades to a flat list until the all-folder sync is enabled.
- **Prep — invoice-arm de-dup.** The queue of jobs approved for cutting now folds recent billing invoices in beside the CRM/estimate pass, so a job that has an invoice but no synced estimate still surfaces — and never as a second card for a job already shown. Two distinct invoices for one customer stay two cards; a re-billed same estimate folds. Fuzzy household-pair name matching ("Alex / Sam Rivera" == "Alex Rivera") without merging distinct given names.
- **Jobs — GPS re-stamp backfill.** A budgeted hourly pass fills GPS on estimate photos whose address was not yet geocoded at finalize time (never a camera photo, never overwriting a recorded fix), through the shared geocoder's cache-key contract. Includes a 6-hour cooldown for un-geocodable addresses and a read-only operator worklist.
- **Theme — overlay-escape contract.** Below 1200px, a widget card hosting a visible full-screen overlay (fixed, `z-index ≥ 1000`) has its stacking isolation dropped so the overlay clears the app-shell bottom nav — without re-parenting plugin markup. Fixes buttons in a plugin's modal being untappable on small screens.

### Changed
- **Receipts — Approve & Send reachable on mobile / Large Text.** The review modal is lifted out of the widget card's stacking context so the bottom nav can no longer cover its action row.
- **Core geocoder** gains a `cache_only` resolve option (a cached-or-null read that consults no networked provider), for budgeted backfills that drain cached addresses before spending any network budget.

---

## [1.8.1] - 2026-09-02

Point release: adds explicit input sanitizers to five administrator-only mailbox settings fields and brings the PHP_CodeSniffer security gate back to green. No user-facing, database, schema, or REST changes. A straight upgrade over 1.8.0.

### Security
- **Boundary sanitizers on five admin-only mailbox inputs.** Five `manage_options` / `edit_users`, nonce-gated admin form reads in the new mail apps now pass their value through an explicit WordPress sanitizer at the point of read: Inbox settings (`ZIB_Admin::save`) `internal_domains` and `client_secret`, and Exchange identity (`ZMI_Admin`) `zmi_upn`, `zmi_aliases`, and `zmi_services`. Every value was already unslashed and parsed downstream, so this is defense in depth, not a fix for an exploitable issue, and there is no behavior change. Nothing in 1.8.0 was exploitable: all queries are parameterized through `$wpdb->prepare()` and there is no unauthenticated data path.

### Notes
- The changed-lines security gate flagged these five reads because the new mail code did not sanitize at the boundary. Its other findings were false positives on safe code (parameterized SQL with interpolated table names, a nonce verified inside a shared helper, integer casts, and pre-escaped output), on lines this release does not touch.
- Theme and apps bundle move to 1.8.1 in lockstep.

---

## [1.8.0] - 2026-09-02

The mail wave. Adds a per-user mailbox connect and assistant as the 20th app, builds the chat assistant's instructions from the business's own settings, ships a one-click sample company for evaluation, and completes a round of hardening.

### Added
- **Email (Inbox), the 20th app.** A per-user mailbox connect and assistant tile in the `Personal` category. Each user connects their own Microsoft 365 mailbox through Microsoft Graph delegated OAuth, read-only (`Mail.Read`, no send), with a two-stage read (metadata first, message body only for in-scope mail), an encrypted token vault, single-flight refresh, and the shared kiosk denied outright. Ships dark and connect-your-own, behind a new Core interface `Zorderz\Mailbox_Connector`.
- **Mailbox identity module** (`ZDZ_Mailbox_Identity`). A roster resolver for mailbox owners. Ships empty and registers no tile of its own.
- **One-click sample company (TestCo).** A made-up company's data (`zorderz/sample-data/testco.zip`) ships in the theme. Tools -> Zorderz Data -> "Load TestCo sample data" populates every app with a fictional company for evaluation. The seed omits the owner user and the WordPress site settings, so loading it never replaces the loader's account or reconfigures their site.

### Changed
- **The chat assistant knows the business from its settings.** The prompt builder assembles the system prompt at runtime from the Business Profile, the Item Engine's catalog, the people on the site (`ZDZ_Party`), Data Permissions, and Rule Governance. The company facts start empty.
- **User-visible labels corrected.** "Integration Health" and the Estimate Creator REST error messages now read clearly.
- **The release checks** also read zips inside the zips.

### Fixed
- **Jobs-to-estimate "Send as job(s)" handoff repaired.** Added an ownership-scoped `zest_detail` endpoint and rewired the estimate bridge. An estimate line now creates a job end to end.
- **Two stale table references corrected** (fail-safe but dead): personal-records reads repointed to `zest_estimates`, and vault-card reads to `zkv_documents`.
- **Integration Health stale class references corrected.** A fresh install now reports 9 of 11 (the two remaining are connect-your-own integration checks).

### Notes
- The mail settings ship empty; a business supplies its own through the Business Profile or an Identity Pack.
- Theme and apps bundle move to 1.8.0 in lockstep.

---

## [1.7.2] - 2026-08-25

Point release: repairs the in-place-upgrade path for the apps bundle and closes three version and configuration congruence gaps found in review. No database, schema or REST changes. A straight upgrade over 1.7.1.

### Fixed
- **In-place apps upgrade skipped its re-activation step.** The bundle re-runs every app's activation on `plugins_loaded` when its version changes, because uploading a new apps zip over an existing install does not fire WordPress activation. The version marker `ZDZ_APPS_VERSION` had been left at `1.6.1` since that release, so on a 1.6.1 → 1.7.x in-place upgrade the marker still equalled the stored value and the re-activation was silently skipped. `ZDZ_APPS_VERSION` now derives from the plugin's own `Version:` header, so it tracks every release and cannot drift again. Fresh installs were never affected (they run activation directly), and per-app database migrations were never affected (each guards itself on its own DB version).

### Changed
- Declared PHP floor aligned to **8.0** everywhere (`composer.json` and both phpcs rulesets) to match the theme and apps `Requires PHP: 8.0` headers.
- `SECURITY.md` supported-versions note corrected (Zorderz is past 1.0, not "pre-1.x").
- Theme and apps bundle move to 1.7.2 in lockstep.

---

## [1.7.1] - 2026-08-24

Point release: display fix found during live functional verification of 1.7.0. No database, schema or REST changes. A straight upgrade over 1.7.0.

### Fixed
- **Estimates widget rendered dark-on-dark.** The widget styled its text with a `--zdz-*` CSS-variable namespace the theme never defines, so on the dark dashboard it fell back to hardcoded light-mode colors. The customer name, every line item and price, the typed textarea text and the open/history cards were all near-invisible. Repointed to the theme's real `--sys-*` tokens (theme-aware across light/dark/sunlight/system). Isolated to this one widget.

### Changed
- Apps-bundle plugin header corrected to **19 apps** (adds Dot Plot) and brought into 1.7.x lockstep with the theme.

### Notes
- Theme and apps bundle move to 1.7.1 in lockstep.

---

## [1.7.0] - 2026-08-24

The workflow release. Adds a workflow spine and the apps that ride on it, an update path for estimates, a schedule-inference service and a visualization app, plus the reliability fix that ends the worker-exhaustion 502s.

### Added
- **Flow substrate + Projects.** A workflow spine (`Zdz_Flow`) with a single state-writer, keyed references, logged dispositions and an event outbox. Every estimate becomes a trackable Project with a Record panel; a fresh install ships with no Projects data.
- **Dot Plot** (19th app). Plots work-item history from the Flow outbox, behind a report-spec validator and an Answer-Authority entitlement gate. Renders whatever sources a business registers; ships with none.
- **Update an existing estimate**. A two-phase preview→commit path with document-preservation, zero-regression and conflict guards, plus vision-on-update. With no billing provider connected, estimates still convert to trackable invoices.
- **Schedule inference + handoff**. An install-date resolver, a Schedule-Job intake, real participants from the Party roster and a CRON inference service that reads without writing.
- **Geo/media location**. A forward geocoder and a media-location classifier that expose only a categorical status to the client; coordinates never leave the server, and media serves through a token proxy.
- **Reliability substrate**. A request guard, service breaker and budgeted sweep that end the worker-exhaustion 502s; alias-tolerant passwordless login; one-click recovery of a lead that failed to reach the CRM; and a Vimeo chapter embed in messaging with the player origin hard-fixed.

### Changed
- The AI client is repaired and routed through the Model Registry, where a business names its models; every app calls the one shared gateway.
- Map links, address linkifying and the commission-coverage view are unified behind shared helpers.

### Fixed
- **Leads privacy gate.** A permission check asked a class that does not exist, so it defaulted open. Any viewer could see others' lead data and revenue in the dashboard. Corrected to the real permissions class.
- **Activity telemetry (`/track`) returned 401.** The front-end used `navigator.sendBeacon`, which cannot carry the REST nonce, so events were rejected. It now uses `fetch({keepalive:true})` with the nonce and records correctly.

### Notes
- The new settings ship empty; a business supplies its own through the Business Profile or an Identity Pack. Most new surfaces stay inert until configured.
- Theme and apps bundle move to 1.7.0 in lockstep.

---

## [1.6.1] - 2026-08-06

Security hardening. A self-review of the data-portability and passwordless-login paths, plus
new repository guardrails so that a change which looks like a bug fix cannot quietly weaken a
security property. No credential was found exposed in any bundle produced during testing; the
export gap below was latent (it would have leaked a key only once one was configured).

### Security
- Company Data export now excludes credentials by an authoritative, self-declaring list (sourced from each module) together with name-suffix and nested-value scanning, instead of a name-substring guess. This closes a gap where the Review Bridge key and a nested calendar OAuth token could travel inside an exported bundle. The same check gates import, so neither direction accepts a secret.
- Passwordless login codes are now rate-limited on the true connecting address rather than a client-supplied forwarding header, with a site-wide backstop that counts wrong-code attempts and a six-digit shape check before lookup, so the code space cannot be swept. Login identity continues to come only from server-side state, never from a request parameter.
- The zip-import path guard is now a pure, unit-tested function (`is_safe_upload_relpath`); both it and the executable-filetype block must survive any change to the extraction loop.
- Company revenue is now withheld from users lacking `view_company_revenue` by a per-metric test (an explicit financial flag, a currency-valued display, or a money-named key) instead of a fixed two-item list, so a new dollar metric added later cannot slip past the shared-kiosk redaction.
- Knowledge documents are now served with `X-Content-Type-Options: nosniff` and, through one shared helper, inline only for a safe allowlist of types (raster images, PDF, plain text) and as an attachment for everything else. This is a no-op for the types the vault serves today, but means a future upload-allowlist change (for example SVG or HTML) cannot become stored cross-site scripting.
- The shared-kiosk exit PIN now throttles wrong attempts (a short lockout after several misses, cleared by a correct PIN), so the short PIN cannot be brute-forced back into the administrator's live session.

### Added
- Repository security guardrails: a hypocrite-commit sentinel that scans the added lines of every pull request (it blocks a request-sourced login identity in the magic-link bridge and unescaped shell calls, among others, and warns on riskier patterns), unit tests that pin the export, import, and revenue-redaction invariants, PHP_CodeSniffer with a security-only ruleset run on changed files (so it flags new risk without failing on pre-existing style), WordPress-harness integration tests, code owners on the crown-jewel files, a pull-request security checklist, a security policy (`SECURITY.md`), and a reviewer guide (`docs/SECURITY-REVIEW.md`).

### Notes
- The fixes are in the theme (Core). The apps bundle version moves in lockstep with no app-code change.

---

## [1.6.0] - 2026-08-05

One upload to get started. A first install used to be two artifacts, the theme and then the
apps. The release theme now carries the apps bundle inside it and, once active, installs and
activates them for you, so standing up a new Zorderz is a single upload.

### Added

- **One-upload onboarding.** The theme ships with the apps bundle vendored under
  `zorderz/bundled/`, and a new `ZDZ_Apps_AutoInstall` (theme `inc/`) installs and activates the
  `zorderz-apps` plugin the first time the theme is active. It acts once, never overwrites an
  apps copy that is already present, and never re-activates apps an operator has deliberately
  turned off. If the host will not let the theme write to `wp-content/plugins` it falls back to a
  one line admin notice with the manual step, so nothing breaks, you just do the old
  two-artifact install. The standalone `zorderz-apps-<version>.zip` still ships and remains both
  the update path and that manual second artifact.
- **Reproducible build.** `build.sh` reads the version from `style.css` and produces both release
  zips, vendoring the apps into the theme for the one-upload artifact. The vendored copy is a
  build product and is gitignored.

### Changed

- The agent install guide (`docs/INSTALL-FOR-AI.md`) now documents the one-upload flow and,
  importantly, the Company Data import as the fast path to a populated install, with the real
  operational notes: you stay logged in through an import even though it swaps in the imported
  owner, the WordPress site settings and media files apply automatically, connection secrets are
  never carried and must be reconnected, and a dry run previews counts before you commit. The
  README gains a short zero to running quick start.

---

## [1.5.0] - 2026-08-04

Comprehensive, frictionless data portability. A Company Data export now carries the media
files and the WordPress site settings the previous bundle left behind, so restoring onto a
fresh install lands ready to use instead of needing a manual cleanup pass.

### Added

- **Media travels with the bundle.** The export now includes the actual upload files (logos,
  photos, and every generated thumbnail size), not just their database references. When media
  is present the download is a single `.zip` (the JSON bundle plus an `uploads/` tree);
  without media, or without ZipArchive on the server, it falls back to the plain `.json`. The
  import accepts either, extracts the files into `wp-content/uploads`, and the references
  resolve with no separate copy step. This closes the gap that left logos broken after a
  migration.
- **Portable WordPress settings.** The bundle now carries a safe allowlist of WordPress-core
  settings (site title, tagline, timezone, date and time formats, week start, and the
  permalink structure) and applies them on import, flushing rewrite rules so pretty URLs work
  at once. Install-specific options (siteurl, home, upload paths) are deliberately excluded,
  and the import only applies allowlisted names, so a bundle can never repoint the new site at
  the old one. This removes the manual "set the title, timezone, and permalinks" steps.

### Changed

- **The import keeps you logged in.** Restoring the owner account replaces the acting admin's
  user row, which used to invalidate the session and bounce you to a login screen mid-import.
  The import now re-issues the auth cookie for the same account, so the session simply
  continues.

### Fixed

- **The Ai client reports the real reason for a failed call.** A missing or invalid Poe key,
  or an unavailable model, previously surfaced as a blank "No response content." The client
  now distinguishes an unset key, a rejected key (HTTP 401 or 403), other HTTP errors, and a
  genuinely empty model response, and it names the model, so a bad key is self-diagnosable.

### Internal

- Deduplicated the meta-filtering shared by the user, post-type, and taxonomy collectors into
  one helper (fewer lines, one code path).

Theme and apps move together to 1.5.0.

---

## [1.4.3] - 2026-08-04

A security and housekeeping release addressing three issues an independent review of the
staging install surfaced.

### Security

- **Credentials are no longer rendered in the clear in Core Settings.** The Poe API key, the
  FreshBooks secret and tokens, the Nutshell key and the Review Bridge key were printed into
  the Zorderz Core Settings form as plain-text input values, so the secrets sat in the page
  HTML for anyone who could open that screen. Those fields are now masked: the form shows
  "currently set (hidden)" with an empty password input, and a normal Save keeps the stored
  value unless you type a new one, so the keys are never echoed back to the browser. (The
  Knowledge Vault screen already showed only a masked hint and is unchanged.)

### Fixed

- **Stock admin Dashboard was unreachable.** Tools -> Stock -> Dashboard denied access ("you
  are not allowed to access this page") and its menu link was malformed, because the Dashboard
  submenu registered before its parent Stock menu existed and orphaned. The submenu now
  registers after the parent (admin_menu priority), so the page loads. The front-end Stock
  widget was unaffected either way.
- **Scheduler connections endpoint returned 403 when the feature is off.** With Connected
  Calendars disabled (the scheduler runs local-only until Mode A is configured),
  `/scheduler/connections` denied even an administrator with a bare 403, which read like a bug.
  It now returns a 404, matching the documented intent that these routes behave as if they do
  not exist while the feature is off. No change when the feature is enabled.

Theme and apps move together to 1.4.3.

---

## [1.4.2] - 2026-08-04

A completeness fix for Company Data Export/Import, found by an independent review of a live
export: it now also carries Zorderz **custom post types** and **taxonomies**. The export
previously handled custom tables, options, users and attachments - but item subtypes are stored
as a taxonomy (`zdz_item_subtype`, with scope/priority/type term meta), and Installation
Receipts and Bug Reports are custom post types, none of which were captured. All are now
discovered by name prefix, like the rest of the export, and restore with their metadata.

### Fixed

- **Taxonomies now export and import.** Zorderz taxonomy terms and their term meta travel with
  the bundle (for example the item-subtype terms and their scope / priority / type), restored
  through the term API so the shared terms tables stay safe. The item-to-subtype assignment
  already survived on each item row, but the subtype definitions themselves did not until now.
- **Custom post types now export and import.** Zorderz post types (Installation Receipts, Bug
  Reports) and their postmeta travel with the bundle, restored preserving ids. Previously only
  attachments were captured among post types, so a business that used Receipts would have lost
  them on migration.

### Notes

- Standard WordPress content (generic posts, pages, comments, core categories and tags) stays
  out of scope by design - that is stock WordPress content, handled by WordPress' own
  Tools -> Export. This feature carries Zorderz-owned data: custom tables, options, users,
  media, and Zorderz-registered post types and taxonomies. Theme fix only; the apps bundle
  moves to 1.4.2 in lock-step.

---

## [1.4.1] - 2026-08-04

A correctness fix for 1.4.0's Company Data Export, found in testing. On some
managed hosts get_users() does not return the password hash, so exported users
carried an empty password and an import could leave the owner's admin account unable to log
in. The export now reads user rows straight from the users table so hashes travel with the
roster, and the import never writes an empty password. Because hashes now travel, treat the
downloaded bundle as sensitive. Theme fix only; the apps bundle moves to 1.4.1 in lock-step.

### Fixed

- **Exported users had no password (import lock-out risk).** collect_users now reads the
  users table directly via $wpdb instead of relying on get_users(), which returned an empty
  user_pass on some managed hosts. Password hashes now export, so logins carry over to the new install.
- **Import never leaves an account password-less.** If an incoming user has no password hash,
  the import preserves the target account's existing password (which protects the admin
  running the import) or, for a brand-new account, sets a strong random password to be reset.

---

## [1.4.0] - 2026-08-04

A new capability: Company Data Export and Import. A business can now take all of its Zorderz
data off one install as a single portable file and restore it on another (a fresh WordPress
plus Zorderz), from Tools -> Zorderz Data. This is the portability, backup, and migration
tool in one, and it reports a manifest of what moved so a migration can be scored. Theme
feature only; the apps bundle moves to 1.4.0 in lock-step with no app-side changes.

### Added

- **Company Data Export / Import (Tools -> Zorderz Data).** Export writes every Zorderz area
  to one JSON bundle: settings and business profile (options), the Item Engine catalog, the
  user roster with roles, all app custom tables (estimates, invoices, knowledge, and the
  rest), and media references, with a manifest of per-area record counts. Import restores a
  bundle onto a fresh install. Built on WordPress' own data-portability conventions: data
  moves through get_option/update_option and typed rows, never a raw SQL find-and-replace
  (which is what corrupts serialized data); tables are discovered by prefix so new apps are
  covered automatically; and rows keep their primary keys so every internal reference stays
  valid on the fresh target. A dry run previews the restore counts before anything is written.
- **Security by construction.** Connection credentials (Poe, FreshBooks, Nutshell, calendar
  OAuth) are never exported: they are removed by an option-name denylist, by scrubbing
  secret-named columns out of table rows, and by skipping credential and queue tables. The
  new install re-connects its own services. Export and import require the manage_options
  capability and are nonce-protected.

### Notes

- Import assumes a FRESH target (empty Zorderz tables); re-import is idempotent. Media files
  travel by copying wp-content/uploads separately; the bundle carries the references so they
  resolve once the files are in place. Users are restored with their original ids, so the
  default admin on the fresh install may be replaced by the imported owner. Log in with your
  existing Zorderz credentials after an import.

---

## [1.3.6] - 2026-08-04

A small cosmetic fix for the built-in estimates. After an estimate parse finished, the gray
"Reading" status label stayed on screen above the priced preview instead of disappearing, so
a completed parse could look like it was still working. The label now clears the moment the
priced preview appears. Theme and apps move together to 1.3.6.

### Fixed

- **Estimate widget "Reading" label did not clear after a parse.** The status element is
  hidden in JavaScript with the hidden attribute, but the widget stylesheet gave it an
  explicit display that overrode the browser's built-in hidden rule, so clearing the status
  left the label visible above the finished preview. A scoped rule now hides the status
  element when it is marked hidden, so the label disappears as soon as the priced preview
  renders. The parse itself was unaffected. Front-end only, no schema change.

---

## [1.3.5] - 2026-08-04

A correctness release for the built-in estimates. The asynchronous estimate text parse
introduced in 1.3.4 returned an empty Ai response ("No response content.") on some managed
hosts, so typing or dictating an estimate produced a parse error instead of a priced preview. The
text parse now runs synchronously again, the path that worked through 1.3.3: it completes
in a few seconds and prices every line correctly. The genuinely slow paths, photo parse
and PDF import, stay asynchronous and are verified working. Theme and apps move together to
1.3.5.

### Fixed

- **Estimate text parse errored on some managed hosts ("No response content.").** 1.3.4 routed the
  text parse through a background job; on those hosts that job's catalog-augmented Ai request
  came back empty every time, while the same input parsed correctly on the synchronous
  endpoint with the identical model and key. The text parse now calls the synchronous
  endpoint directly, as it did through 1.3.3, so dictated or typed estimates return their
  priced preview again. A text parse completes well under a managed host's gateway timeout,
  so the background job it briefly used was never needed. The photo parse and PDF-import
  paths remain asynchronous (they are slow and their background jobs are confirmed
  working). No schema change.

---

## [1.3.4] - 2026-08-04

An enhancement to the built-in estimates. The Ai-assisted estimate parse now runs as a
background job the browser polls, instead of holding one request open, so a slow parse
can no longer approach a managed host's gateway timeout and return a 502. This is the
same async pattern the Chat assistant already uses; the synchronous parse remains as an
automatic fallback if the enqueue fails. Theme and apps move together to 1.3.4.

### Changed

- **Estimate text parse is now asynchronous.** Typing or dictating an estimate and
  pressing Parse now enqueues a background job and polls for the result (showing parse
  progress), rather than running the parse inside one long request. A slow, catalog and
  Ai-augmented parse can no longer hit the gateway timeout that produced a 502; it always
  completes and shows the priced preview. The previous synchronous parse is kept as an
  automatic fallback when the job cannot be enqueued, and the photo and PDF-import paths
  (already asynchronous) are unchanged. No schema change.

---

## [1.3.3] - 2026-08-03

A correctness release for the built-in estimates. Estimates created by dictating or
typing them (the Ai-assisted path) were being saved with every price at $0.00 because
the catalog price lookup asked the Item Engine with the wrong id. Catalog prices now
resolve as they should, overpaid invoices no longer show a negative amount due, and the
Estimates widget status text renders correctly. Theme and apps move together to 1.3.3.

### Fixed

- **Ai-parsed estimates priced every line at $0.00.** The catalog price resolver passed
  the item id where the Item Engine expects a pricing-scheme id, so it never resolved
  and each line fell back to $0.00 (the no-Ai fallback parser already worked around
  this). It now resolves from the scheme id, and the price fill asks for the unit rate
  (quantity one) so a per-unit price is not multiplied by the quantity a second time.
  Dictated or typed estimates now carry their catalog prices.
- **Overpaid invoices showed a negative amount due.** A payment at or above the invoice
  total now clamps the amount due at zero everywhere it appears (the management console,
  the printable invoice, the import review, and the payment response) instead of showing
  a negative figure.
- **Widget status text showed a raw HTML entity.** The Estimates widget status (for
  example while reading or creating an estimate) rendered a literal entity instead of an
  ellipsis; it now shows a proper ellipsis.

---

## [1.3.2] - 2026-08-03

A front-end hotfix for the Estimates widget. On the dashboard the widget's script
could evaluate before the theme finished injecting the widget markup, so it found no
root element and stopped: the Open and History lists stayed on the "Loading"
placeholder and the tabs did not respond. The widget now initializes when its markup
is present. Server side was already correct; this is a front-end fix only. Theme and
apps move together to 1.3.2.

### Fixed

- **Estimates widget did not initialize on the dashboard.** The widget script loads in
  the footer and could run before the theme's renderWidgets() injected the widget
  markup, so it bailed on a missing root and never bound its tabs or loaded its lists;
  the Open and History panels sat on the "Loading" placeholder forever. It now boots
  when the markup is present, waiting for the theme's zdz_widgets_rendered event with a
  DOMContentLoaded handler and a short poll as fallbacks, and it guards against double
  initialization. The estimate list, the tabs, and the parse-to-create flow work again.
  The server side was already correct (the list endpoint and the estimate preview route
  both respond normally). No schema change.

---

## [1.3.1] - 2026-08-03

A hotfix for a site-down bug. Under one upgrade path a Knowledge Base database
column could be missing while the module still expected it, and on PHP 8.4 the
resulting query error could take the whole site down with a 502 on every page.
The Knowledge Base now repairs its own schema on every load instead of only when
its internal version number advances, so a missing column or index is added back
automatically. Theme and apps move together to 1.3.1.

### Fixed

- **Site-down 502 from a missing Knowledge Base column.** The Knowledge Base read
  paths query an `is_pricing_authority` column. If that column was absent, PHP
  8.4 turned the failed query into a fatal error and every page returned a 502.
  The module now verifies and heals its own table on every load, independent of
  the stored version number, adding any missing column or index in place. A short
  transient records that the schema is healthy, so the check costs nothing on the
  common path.

---

## [1.3.0] - 2026-08-03

A features-and-cleanup release. The headline is a built-in way to bring an existing
business's paperwork in: upload a PDF estimate or invoice and import it. Chat turns no
longer block, the app headers and Scheduler label read "Zorderz", and the docs are tidied. Theme and apps move together to 1.3.0.

### Added

- **Manual PDF import for estimates and invoices.** Upload an existing business's PDF
  estimate or invoice and it is parsed into the same canonical document model the built-in
  generator uses, then shown in an editable preview to review and confirm before anything
  is saved. Text is extracted in the browser (vendored pdf.js: no server-side PDF
  dependency and nothing to install); parsing uses the configured Ai model when present,
  with a paste-the-text or manual-entry fallback when it is not, or when a PDF is
  image-only. Totals are reconciled against the printed total and any mismatch is flagged,
  never silently corrected. This is the on-ramp for someone migrating onto Zorderz: their
  history comes with them. Nothing is trusted to the model for a side effect; a human
  confirms every import.
- **Single-operator mode (off by default).** A solo owner who runs everything can turn on
  one setting to self-schedule their own jobs and close them with a self-attested
  completion, instead of being blocked by the dispatcher-and-crew rules (assignment by a
  dispatcher, two-party sign-off) that a one-person shop cannot satisfy. With the mode off,
  every existing multi-user guard is unchanged.

### Changed

- **Chat turns are now asynchronous.** A slow, vault-augmented turn used to hold one
  request open long enough to hit a managed host's gateway timeout and return a 502. The
  turn now runs as a background job the browser polls, so it always completes and is saved.
  The previous synchronous path remains as a fallback, every answer still passes through
  the same Answer Authority gate, and shared-device (kiosk) turns stay synchronous and
  unrecorded as before.
- **App headers and Scheduler labels read "Zorderz".** The bundle's app headers read "Zorderz X", and the Scheduler's admin label, cron entry, and log beacons read "Zorderz Scheduler".

### Docs

- Removed every em and en dash from the repository's Markdown (README, changelog, contract
  specs, app READMEs), per house style.
- Confirmed a clean install ships empty: activation creates roles and the generic
  Login/Register/Terms pages only, and every business-data path (Item Engine,
  Compensation, Business Profile, Identity Pack, the demo catalog) is create-schema-only or
  hand-applied, never seeded.

### Verification

Both zips rebuilt at 1.3.0; 286 PHP files parse clean; the new client scripts parse clean;
imports write only through the existing manage_options-gated endpoints; the async chat path
preserves the synchronous fallback and the outbound gate.

---

## [1.2.0] - 2026-08-02

The release that came back from the first full end-to-end install: a business set
up from scratch on a clean WordPress, then actually used. 1.1.0 proved the platform
boots; 1.2.0 is what using it surfaced, plus the first built-in, no-external-API way
to run estimates and invoices.

**Unified versioning starts here.** From 1.2.0 on, the two artifacts ship on one
number: "Zorderz 1.2.0" is theme 1.2.0 and apps 1.2.0, and they move together from
now on. The apps inside the bundle keep their own internal version constants (each
drives its own schema migrations); it is the distribution that is single-numbered.

### Added

- **A built-in estimate and invoice generator that needs no external billing API.**
  One shared document engine renders estimates and invoices in a single consistent,
  print-ready layout, pulling the company header straight from the Business Profile
  so both look on-brand and identical. Line items and pricing come from the Item
  Engine, so pricing is deterministic and works fully offline. An estimate converts
  to an invoice (continuing an existing number sequence), and payments are recorded
  and tracked from sent, to partial, to paid. Staff drive all of it from a
  self-contained console. This is deliberately **documents and payment tracking
  only**: not a billing gateway, not inventory, not accounts-receivable aging, and
  not a CRM. It is the floor that lets a business whose only tool is Zorderz operate
  from day one; a connected provider (Stripe, FreshBooks) stays the system of record
  when present and maps onto this same model.
- **A generic document importer**, so an existing business's estimates and invoices
  can be brought in and tracked. The manual PDF-parsing front end is designed and
  endpoint-ready and is the next milestone.
- **The Knowledge Vault now feeds the Chat assistant.** An indexed, permitted
  document becomes answerable in Chat through the single neutral data seam the
  assistant reads each turn from. Visibility is enforced at the source, so wiring
  the two together added reach, not exposure.
- **An admin debug-log reader**, with opt-in capture of PHP error output to a
  readable file, for managed hosts that keep no readable log by default. Off by
  default.

### Fixed

- **Config screens were denied to a full administrator (blocker).** Business
  Profile, Identity Pack and the Item Engine admin returned "you are not allowed to
  access this page," because the submenus registered before their parent menu
  existed. The parent is now registered first.
- **User Management rendered blank**, gated on a stale hook id. Corrected.
- **The Estimates app was unusable without a billing API.** It hung forever on a
  failed call (now degrades to an honest error), required an external provider to
  create an estimate (now falls back to a local number), and priced everything at
  zero because the price resolver was handed the wrong id (fixed).
- **The Knowledge Vault could accept no documents at all (severe).** Two columns
  were declared only in a version-gated migration that fresh installs skip, so every
  upload failed with "Failed to create document record." Both now live in the table
  definition and self-heal on every install and upgrade.
- **Knowledge Vault file storage hardened** for managed hosts where a deny-all
  `.htaccess` is inert: vault files now write under an unguessable per-file random
  subdirectory.

### Changed

- **The theme is titled "Zorderz Core"**, and the apps bundle "Zorderz Apps".
- **Both artifacts renumbered to 1.2.0** in lockstep (see "Unified versioning"
  above).

### Scope, on purpose

The built-in estimates and invoices are documents and payment tracking, nothing
more. Zorderz does not aim to become a CRM (the system of record for the whole
customer relationship: contacts, accounts, the sales pipeline, activity history and
reporting) or a comprehensive billing platform. WordPress is the wrong place to
store and move that much data, and duplicating a CRM inside it would only bloat the
database and slow the apps. Compatibility with external CRMs is the path, through
the same Connections layer that already handles billing, scheduling and Ai;
WooCommerce is not involved.

### Still pending

A few labels need polish (cosmetic); chat turns are
synchronous (a slow one can hit a managed-host origin timeout, and async is the next
hardening); and the manual PDF import front end is designed but not yet built.

### Verification

Both zips rebuilt at 1.2.0; PHP files parse clean; the REST surface stays under the
single `zorderz/v1` namespace; the release checks pass; and the estimate, invoice and payment lifecycle (create,
convert, record payment through to paid) was exercised on a live install through the
console UI.

---

## [1.1.0] - 2026-08-01

This release adds eight new Core services to the theme and brings fourteen apps
into the bundle. What varies between businesses is configuration: a business
supplies its own values through the Business Profile or an Identity Pack.

### Added: Core services (theme)

Eight new Core services land in the theme: the **Item Engine** and its **admin
screen**, **Answer Authority**, **Rule Governance**, the **Model Registry**,
**Compensation**, **Document Conventions**, and a provider-agnostic
**Connections / Token Service**.

- **Item Engine**: one admin-defined catalog of Products and Services (two types,
  fixed) with user-named subtypes, aliases, attributes, measurement units and
  reusable pricing schemes. It is the authority for the cross-app **counts
  contract**. Ships with an empty catalog; activation creates schema only, never
  data. An optional, clearly-marked fictional sample set can be applied by hand.
- **Answer Authority**: the single outbound gate for chat, email, push, digest
  and stream. It decides whether a figure may be stated and at what confidence
  tier (confirmed / derived / inferred), so the assistant cannot quietly state a
  number it isn't allowed to.
- **Rule Governance**: a business's operating rules as typed, parameterised
  objects. The assistant's prompt is a *rendering* of the rule set. A business adds
  and narrows rules but can never override the platform's safety floor.
- **Model Registry**: configurable model slots. Each task's model is chosen in
  settings and swapped without code changes.
- **Compensation**: commission structures, piece rates and floors, as
  configuration. Never seeded, sampled or shipped with data.
- **Document Conventions**: how a business writes and numbers its paperwork,
  applied when a document is written out.
- **Connections / Token Service**: provider-agnostic. A provider (billing, CRM,
  scheduling, Ai) is registered once: credentials, OAuth, endpoints, redirect
  URIs, refresh policy.

### Added: theme

- **Party roster service** (`ZDZ_Party`): the one authoritative answer to "which
  person?", used by share pickers, assignees, participant lists and mentions. A
  person is selectable if they are an active user with a valid email, and nothing
  else gates them, in particular, selectability is **not** filtered by whether
  the user holds a given app's grant, so something shared with a colleague reaches
  them whatever apps they have. Published at
  `GET /wp-json/zorderz/v1/party/people` and via the `zdz_selectable_people`
  filter; email stays server-side.
- **Connected Calendars** in Settings → App Authorizations. The
  `app-authorizations` payload now runs through a `zdz_app_authorizations` filter
  so a plugin can register its own authorization entries; the card renders only
  when a plugin adds a `calendars` entry, and deep-links into the scheduler's own
  per-user connect flow via `?zdz_connect_calendar=open`. No OAuth lives in the
  theme.

### Added: apps

The bundle has **18 apps**:

**Quick-ID, Game, Invoices, Knowledge Base, Scheduler, Jobs, Surveys, Stock,
Leads, Prep, Receipts, Estimates, Commission,** and the **Chat** assistant.

Each app reads its identity from the Core services and registers through the
theme's plugin API. Each declines to register when its dependencies are missing,
so a partial install degrades to fewer tiles rather than a broken dashboard, and
a fatal in one app is isolated from the others.

### Changed

- **Every app counts and names what the business sells from its one catalog**
  (the Item Engine's counts contract). Count categories are the catalog's own
  **Items**, so "how many of a given kind?" is a grouping question.
- **Connections are provider-agnostic** (see above): one registration layer for
  every service.

### Deferred

Named honestly rather than shipped half-done:

- The **Chat** app ships as the assistant; a data planner, an auditor, a memory,
  a voice layer, and starter prompts come later.
- The **Team** (messaging) app answers under a REST namespace of its own. It
  registers and calls the same string, so nothing is broken; a later release
  aligns it with the others.
- A set of cosmetic changes (status-chip palette, widget-header navigation,
  layout-shift guards, mobile tap-target utilities) is not in this release.

### Verification

- **283 PHP files** parsed with `php -l`, zero failures.
- REST surface consolidated under the single `zorderz/v1` namespace (referenced
  from one `ZDZ_REST_NS` constant), the sole exception being the deferred Team app.
- The release checks pass on both zips.
- Acceptance is exercised against the WordPress kernel harness scenarios: boot,
  fresh install, upgrade path, the Identity Pack lifecycle, and the packaging
  gate. The harness proves nothing fatals, that data migrates, that apps register
  and that routes and tables are created, it does not prove the browser UI, which
  is why a running install remains the real test.

---

## [1.0.1] - 2026-07-27

The release that came back from actually installing 1.0.0. One fix below is the
difference between the app working and every server call silently failing.

### Fixed

- **The app was calling the wrong REST address.** Every route is registered under
  `zorderz/v1`, but the four places that hand the base URL to the browser had it
  wrong, so every request (uploads, dashboard data, preferences, KPI figures)
  returned a clean 404 with nothing in the log. Fixed in all four; the namespace is now a single
  `ZDZ_REST_NS` constant instead of a string repeated across files that have to
  agree, and a boot test asserts that the base handed to the browser matches a
  namespace the server actually answers on, so this fails loudly in future.
- **The sidebar shows the business's own initials** when no logo is uploaded.
- **The nav and login logos come from the Business Profile**, then from the logos
  set in the Customizer.
- **The login screen shows the Business Profile's tagline.**
- **Setting a palette did nothing**: the brand CSS printed before the stylesheet,
  so equal `:root` specificity let the stylesheet win. Now attached to the
  stylesheet's own handle.
- **Reverting an Identity Pack appeared to do nothing**: revert wrote the option
  directly instead of through the setter, so the request-level cache was never
  cleared.
- **The pack reader mangled quoted values followed by comments**, and did not
  understand the inline `{ all: true }` map a pack uses to grant a role every app.
  Both fixed.
- **Four duplicate module files were shipping** in the bundle. Removed; packaging
  is now a script.
- **The app's manifest is generated from the Business Profile** and served at
  `/zdz-manifest.json`. A static `manifest.json` that was shipping beside it is
  removed.

### Added

- **Business Profile** (Zorderz → Business Profile): the one place names, contact
  details, domains, outgoing mail identities, locale, logo artwork and the color
  palette live. Everything ships empty or inherited from WordPress; a blank
  field means *inherit*, and the screen shows what it's inheriting. The palette is
  an eleven-step brand ramp across four display modes, so eleven values re-skin
  the whole interface without touching CSS.
- **Identity Packs** (Zorderz → Identity Pack): a business as a folder of YAML or
  JSON. Preview shows the real before-and-after; applying requires typing `APPLY`,
  takes a snapshot, and is logged; Revert restores exactly what was there. A pack
  cannot create, rename or remove a role. Two of the fifteen pack files
  (`profile`, `org`) are read by this version; the rest are recognized and
  reported, never silently ignored. An example pack ships inside the theme.

### Changed

- **Role app-grants can say "everything" explicitly**, stored as a literal `true`
  rather than reusing `null`, so *not configured* and *configured to everything*
  are never the same value.
- **An app grant for Jobs** can be saved before the app arrives.

### Setup note

Set **Settings → Permalinks → Post name**. Under plain permalinks, `/wp-json/`
returns your homepage as HTML and the generated manifest at `/zdz-manifest.json`
won't resolve.

### Verification

Four scenarios against the WordPress kernel harness, all clean (upgrade path,
fresh install, the full Identity Pack lifecycle, the packaging gate): 71 PHP files
parsed with zero failures; 49 REST routes under `zorderz/v1` with the browser base
asserted to match a registered namespace. The harness proves the kernel boots, data migrates, apps register and routes
and tables are created, it does not prove the browser UI, which is how the
namespace bug reached a real install in the first place.

---

## [1.0.0] - 2026-07

The first release of Zorderz.

Zorderz is an open-source WordPress platform any field-service business can
self-host. 1.0.0 established the shape everything since builds on:

- **The two-artifact model**: a theme (the platform kernel) plus an apps bundle
  (one plugin containing several apps), installed theme-first.
- **One set of names**: one PHP class prefix and one REST namespace
  (`zorderz/v1`), referenced everywhere it's needed.
- **Core ships empty**: a business supplies its own values.
- **GPL-2.0-or-later**, the license Zorderz ships under.

What installing it on a site brought up was fixed in 1.0.1.
