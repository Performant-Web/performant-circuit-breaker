# Roadmap

**Now: v0.1** (the free scope in SPEC §7, and every **v0.1** row of the parity table in SPEC §4). The planner fills this repo's queue with `ready` issues from SPEC.md; the developer takes the highest-priority, then oldest, pickable one (factory DECISIONS rows 90, 94 and 108).

**Build order:** Milestone 1: `Lifecycle`, `Host\Normaliser`, `Request\Classifier`, `State\Store`, `State\Recorder`, `Request\Observer` and the lab (§12): watching only, F1. Milestone 2: `Policy\NeverBlock` and `Policy\Mode`, then `Request\Gate`: F2, F3 and F4. The never-block lists come before the gate, because blocking the wrong host is the worst failure. Milestone 3: `Caller\Resolver`, `Admin\HostsScreen` and the REST routes: F5 and Try now. Milestone 4: `Cli\Command`, `Loader\MuInstaller`, the failure log's retention and cap. Milestone 5: Copy diagnostics, the privacy tools, uninstall and the multisite suite. Open question 1 (the payment-host list, read from sources) is answered before milestone 2.

**v0.2** (after the v0.1 milestones; v0.2 issues do not wait for a release): the outbound request log, F12 in SPEC §8. Milestone 6: `Log\Requests` and `Admin\RequestLogTab` (SPEC §9, components 14 and 15), then the F12 tests in SPEC §12 and the §10 budget rows for the log.

**Next:** feedback from the first users, then the **later** rows of the parity table, then the Pro candidates in SPEC §7 (in the Pro repo, once v0.1 ships).
