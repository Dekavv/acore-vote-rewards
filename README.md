# ACore Vote Rewards

A WordPress plugin that lets players vote for the server on toplists and gives them points when the toplist confirms the
vote. For any [AzerothCore](https://www.azerothcore.org/) server whose website uses [myCred](https://mycred.me/) and
[acore-cms](https://github.com/azerothcore/acore-cms).

![A vote from start to end in demo mode](docs/demo.gif)

> **Status: only tried on my PC.** It runs on a local WordPress with myCred, acore-cms and made-up accounts, in a demo mode
> that imitates the toplists. No vote from a real toplist has been received yet. If you try it with one, please open an
> issue and tell how it went. Made with the help of AI (Claude).

## What it does

**For players**

- One page with all the toplists, how long until the next vote, the balance and the latest votes
- The points arrive on their own when the toplist confirms the vote, without reloading the page
- English, Spanish, German, French and Italian, on computers and phones

**For the owner of the server**

- Everything can be changed in the settings: level needed, points per month, points per vote, hours between votes, accounts
  per IP
- A neutral look for any server, with colours that can be changed, and a ChromieCraft one
- Demo mode for each toplist, to try everything before registering the server anywhere
- Going live is filling in the server and the secret of the toplist
- Totals of the month, and the last call received from each toplist with what happened to it

**Against abuse**

- Points are only given when the toplist confirms the vote, never for the click
- Every vote has a one-time code, so it can't be repeated or invented, and the account name is never sent to the toplist
- A character of level 60 is needed, checked when voting and again when giving the points
- 12 hours between votes, 5,000 points per month at most and one account per IP. The IP is only stored as a hash

These numbers are only a starting point, all of them are in the settings.

## Screenshots

| Vote page | Without a character of level 60 |
|---|---|
| ![Vote page after a vote](docs/vote-page.png) | ![Voting is locked and the page says why](docs/level-required.png) |

| Imitation of a toplist (demo mode) | On a phone |
|---|---|
| ![Demo page of TopG after a vote](docs/demo-toplist.png) | <img src="docs/mobile.png" alt="The toplists one under the other" width="260"> |

| Look, rules and totals | Setting up a toplist |
|---|---|
| ![Settings of the rules](docs/settings-rules.png) | ![Settings of one toplist with the steps to go live](docs/settings-toplists.png) |

## How it works

1. A logged-in player presses "Vote". The site creates a one-time code and adds it to the toplist's vote link, so the
   account name never leaves the site.
2. The player votes on the toplist.
3. The toplist calls the site ("postback") and sends the code back.
4. The site checks the call, gives the points once and shows when the player can vote again.

## Supported toplists

| Toplist | How the call is checked | Documentation |
|---|---|---|
| TopG | Key in the address and TopG's fixed IP | https://topg.org/postback-help |
| Arena-Top100 | Key in the address and shared secret | https://www.arena-top100.com/incentive/ |
| MMTop200 | Key in the address and shared secret | https://mmtop200.com/postback |
| GameTop | Key in the address and shared secret | https://gametop.gg/vote-api |
| TopServer | Key in the address only, it sends nothing else | https://topserver.live/faq#callback |

The formats come from that documentation. No real call from a toplist has been received yet. The vote links of TopG,
TopServer and MMTop200 were opened with a code like ours and accept it, without voting.
More can be added with the `acore_vote_rewards_sites` filter. TopServer sends no voter IP, so the limit per IP doesn't
apply there.

## Who can vote

Only accounts with at least one character of level 60 or higher (set it in the settings, 0 = everyone). Deleted
characters don't count. The level is read through the AzerothCore WordPress plugin (acore-cms) when the player presses
"Vote" and again when the toplist confirms it.

If the characters can't be read, nobody can vote until they can. A confirmation that arrives in the meantime is answered
with a 503 so that the toplist can send it again.

## Points

You set how many points an account can earn per month (5,000 by default). The value of a vote is worked out from it:

    monthly limit / (active toplists x votes per toplist in a 31-day month)

| Active toplists | Points per vote | Most an account can earn in 31 days |
|---|---|---|
| 1 | 80 | 4,960 |
| 2 | 40 | 4,960 |
| 3 | 26 | 4,836 |
| 4 | 20 | 4,960 |
| 5 | 16 | 4,960 |

To give a fixed value instead, set "Fixed points per vote". The monthly limit still applies.

The limit is also checked on every vote, in case toplists are added or removed in the middle of a month.

## Demo and live

Each toplist is off, in demo or live. All of them start in demo:

- **Demo**: only administrators see it. Pressing "Vote" opens an imitation inside the website, which makes the same call the
  toplist makes, to the same address. The real toplist is not contacted. The points are real.
- **Live**: every player sees it and votes on the real toplist.

The points of the month are shared out between the live toplists. The ones in demo only count while none is live.

## Set up

Download `acore-vote-rewards.zip` from the [latest release](https://github.com/Dekavv/acore-vote-rewards/releases/latest)
and upload it in Plugins > Add New > Upload Plugin. It needs WordPress 6.5+, PHP 7.4+, myCred and, for the level check, the AzerothCore WordPress plugin.

1. Activate the plugin.
2. Put `[vote_rewards]` on the page where players vote, and try it in demo as an administrator.
3. In Settings > Vote Rewards, write the name of your server and check the rules.
4. Behind Cloudflare: tick the Cloudflare option, and let `/vote-callback/*` skip the bot checks.
5. Make sure WordPress cron runs, it deletes old votes once a day.

To go live, in Settings > Vote Rewards, for each toplist:

| Toplist | Where the postback address goes | Your server | Secret |
|---|---|---|---|
| TopG | Edit server > Postback URL | The number in the address of its page | No |
| Arena-Top100 | Dashboard > Callback URL | Your user name there | API secret, in its dashboard |
| TopServer | Servers > Edit > Callback URL | The name in the address of its page | No |
| MMTop200 | Settings > Postback URL | Server ID | Postback Password, you choose it there |
| GameTop | My Servers > Website Callback | The name in the address of its page | In My Servers |

Fill in the data, choose Live and save. Then vote once and look at "Last call received". The website has to be public, with
https and without a port, and the address has to be the final one: TopG doesn't follow redirects.

"Check this address" calls from the server itself, so it can't see everything a toplist would meet from outside.

## Languages

English, Spanish, German, French and Italian. The page follows the language of the site. The German, French and Italian
texts have not been read by a native speaker yet.

## Look

Choose it in Settings > Vote Rewards > Look:

- **Modern**: neutral blue with its own background, so it can be read on light and dark websites. It uses the fonts of the
  website.
- **ChromieCraft**: the colours of [chromiecraft.com](https://www.chromiecraft.com/), its title font if the website loads
  it, and its name in the text when "Name of your server" is empty. It has no background of its own, so it needs a dark
  website.

<a href="docs/chromiecraft/vote.png"><img src="docs/chromiecraft/vote.png" alt="Vote page with the ChromieCraft look" width="240"></a> <a href="docs/chromiecraft/level.png"><img src="docs/chromiecraft/level.png" alt="Level needed, with the ChromieCraft look" width="240"></a> <a href="docs/chromiecraft/demo.png"><img src="docs/chromiecraft/demo.png" alt="Demo page with the ChromieCraft look" width="240"></a>

The name of the points is the one set in myCred. The title of the page is the one you give it in WordPress.

For your own colours, add this to the CSS of your website. These are some of the variables, all of them are at the top of
`assets/vote.css`:

    .avr { --avr-accent: #e05a47; --avr-accent-hover: #f07a69; --avr-background: #141414; --avr-surface: #1e1e1e; }

The toplists are in one line, or one under the other when there is less than 700px of room.

The logos in `assets/logos` belong to each toplist and are not covered by the licence of this plugin. Another one can be
set for each toplist in the settings.

## What has been tested

117 checks on the local website pass: false, repeated and simultaneous calls, the limits, the level, all five call formats,
the settings, the looks and the languages. Not tested yet:

- Calls from the real toplists
- A public website: Cloudflare, page cache and language plugins such as WPML
- Different WordPress themes, light ones above all

## Privacy

Voter IPs are stored only as a keyed hash and deleted with the vote history (60 days by default).

## For developers

- `acore_vote_rewards_can_use_demo` (filter: bool): who can vote in demo. Demo votes give real points, so don't open it to
  players.
- `acore_vote_rewards_can_earn` (filter: bool, user ID, toplist): return false to refuse the points for a reason of
  your own.
- `acore_vote_rewards_highest_character` (filter: null, user ID): return `['name' => ..., 'level' => ...]` to read the
  characters without acore-cms.
- `acore_vote_rewards_rewarded` (action: user ID, toplist, points): runs after the points are given.

## Licence

GPL-2.0-or-later, except the logos in `assets/logos`.
