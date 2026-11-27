"""Build the 71-group design review from private SELECT-only evidence.

The per-group judgements below are proposals from title/category/relationship
review, not an automatic identity classifier or departmental decisions.
"""
import csv
from collections import Counter, defaultdict
import hashlib
import json
from pathlib import Path
import re
import sys

REVIEWED_COHORT_SHA256 = '12a4c81fce0af79667e405582ed15fec3e4bb8bcbac3dc6153ce32358e511dcd'

ASSESSMENTS = {
1:('SERVICE_SCOPE','Naming request and naming appeal; same stored lot set.','Separate naming service classification from PKM; model appeal paper against the verified naming request.'),
2:('SERVICE_SCOPE','Development proposal and road-naming request; stored lot sets differ.','Keep identities distinct pending service/extent confirmation; correct reference-only grouping if unrelated.'),
3:('SERVICE_SCOPE','Two naming proposals describe different scope and stored lots.','Review naming application/phase identity before selecting any common parent.'),
4:('SERVICE_SCOPE','Garden/road naming versus building/road naming on the same stored lots.','Resolve naming scope and revision identity; retain both source papers.'),
5:('SERVICE_SCOPE','Naming papers describe different phases/components and stored lots.','Keep separate pending naming/phase boundary review; permit project-level relationship only with evidence.'),
6:('SERVICE_SCOPE','Industrial versus industrial/commercial naming descriptions; differing stored lots.','Verify naming extent and parcel lineage; do not collapse on common reference.'),
7:('SERVICE_SCOPE','Titles mix planning-development and naming language; differing stored lots.','Resolve service misclassification and underlying application identity before paper attachment.'),
8:('SERVICE_SCOPE','Three naming/revised naming papers on equal stored lot sets.','Propose a naming-request history with paper revisions after service-owner confirmation.'),
9:('SERVICE_SCOPE','Near-identical naming proposals on equal stored lots in different months.','Naming paper-history candidate; verify request identity and decision sequence.'),
10:('SERVICE_SCOPE','Garden/road naming descriptions differ in development scope; stored lots overlap.','Review phase/extent boundaries; preserve potentially separate naming requests.'),
11:('OBJECTION_PAPERS','Bantahan and OSC categories; related earthworks descriptions and equal stored lots.','Propose distinct objection/hearing and main-submission papers under a verified application.'),
12:('OBJECTION_PAPERS','Bantahan and OSC categories; existing/light-industry wording and equal stored lots.','Keep category/paper roles distinct; reconcile declared use without replacing earlier particulars.'),
13:('APPEAL_PAPERS','Base development proposal and appeal against approval conditions.','Propose condition-appeal paper linked to the original application and pinned decision evidence.'),
14:('OBJECTION_PAPERS','Bantahan and OSC categories with substantially similar industrial proposals.','Propose separate objection and committee papers; confirm common application from source file.'),
15:('SEPARATE_IDENTITY_REVIEW','Different warehouse uses and disjoint stored lots in the same source month.','Prioritise possible reference collision; retain distinct application identities unless parcel/application lineage resolves it.'),
16:('RELATED_ACTIONS','Two appeals concern different infrastructure/phase obligations on equal stored lots.','Model distinct requests/issues against the verified case; do not collapse their conditions or outcomes.'),
17:('APPEAL_PAPERS','Parking proposal followed by appeal about bus-parking provision.','Propose appeal/action paper history; verify the exact original decision and subject extent.'),
18:('SEPARATE_IDENTITY_REVIEW','Withdrawal/appeal and change-of-use descriptions differ with disjoint stored lots.','Review mixed or misgrouped source identities; withdrawal must target its evidenced application only.'),
19:('APPEAL_PAPERS','Residential proposal and facility-condition exemption appeal; one brief unextracted.','Propose condition-appeal relationship but hold parent selection until missing brief evidence is reviewed.'),
20:('PAPER_HISTORY','Base proposal and compliance-with-conditions paper on equal stored lots.','Propose a compliance-event paper under a verified application; keep technical assertions versioned.'),
21:('APPEAL_PAPERS','Base phased proposal and appeal against approval conditions.','Propose appeal paper linked to the original application/decision; retain phase-specific scope.'),
22:('OBJECTION_PAPERS','Bantahan and OSC categories with near-identical alteration proposal.','Propose objection/main paper roles; retain independent source dates and evidence.'),
23:('APPEAL_PAPERS','Development proposal and traffic-condition appeal.','Propose condition-appeal paper; link affected traffic requirement and decision explicitly.'),
24:('APPEAL_PAPERS','Base rehabilitation proposal and exemption appeal over technical requirements.','Propose an exemption-request paper with source conditions; do not change application approval state.'),
25:('SEPARATE_IDENTITY_REVIEW','Housing components/counts change and stored lot sets are disjoint.','Review revised extent versus separate submission; use plan/source lineage before canonical identity selection.'),
26:('OBJECTION_PAPERS','Bantahan and OSC papers differ in temporary/permanent wording.','Propose paper roles but flag material duration/particulars difference for officer review.'),
27:('OBJECTION_PAPERS','Bantahan and OSC papers with matching development scope and lots.','Propose objection/hearing and main paper history after file-lineage verification.'),
28:('OBJECTION_PAPERS','Bantahan and OSC papers differ in phase labelling.','Propose paper roles with phase-specific assertions; do not overwrite original scope.'),
29:('OBJECTION_PAPERS','Bantahan and OSC papers have differing component counts.','Keep two evidence versions and require component/plan reconciliation before common-parent acceptance.'),
30:('OBJECTION_PAPERS','Bantahan and OSC papers have matching main component descriptions.','Propose objection/main paper children under the verified application.'),
31:('OBJECTION_PAPERS','Bantahan and OSC papers describe the same rebuild proposal with wording variation.','Propose paper history; preserve original wording and source precision.'),
32:('APPEAL_PAPERS','Residential proposal and appeal signal on the same stored lots.','Propose an appeal paper after confirming which decision/conditions it challenges.'),
33:('OBJECTION_PAPERS','Bantahan and OSC papers concern a concrete-plant proposal.','Propose objection/main paper roles; verify planning/environmental subject is unchanged.'),
34:('OBJECTION_PAPERS','Bantahan and OSC papers describe agricultural parcel subdivision.','Propose paper roles but confirm service subtype and subdivision identity.'),
35:('SEPARATE_IDENTITY_REVIEW','Hotel change-of-use versus factory construction; disjoint stored lots.','Highest-priority reference-collision review; preserve distinct identities and propose MIDR split only on confirmed lineage.'),
36:('OBJECTION_PAPERS','Bantahan and OSC papers concern a childcare change-of-use proposal.','Propose objection/main paper history after confirming premise and application identity.'),
37:('SEPARATE_IDENTITY_REVIEW','Different commercial uses/premise descriptions with disjoint stored lots.','Prioritise separate-application or source-copy-error review; do not merge by reference.'),
38:('SERVICE_SCOPE','Naming requests concern different plots/phases despite equal broad stored lot set.','Model separately scoped naming requests if confirmed; shared parcel coverage does not establish one request.'),
39:('SERVICE_SCOPE','Planning change-of-use and naming paper; category differs and stored lots are disjoint.','Review service/reference collision; preserve separate service identities rather than a single PKM.'),
40:('SERVICE_SCOPE','Naming request and naming appeal for the same described industrial development.','Propose naming-service paper history with appeal role after service classification is approved.'),
41:('SERVICE_SCOPE','Planning-development wording and naming-development request are mixed.','Confirm whether a referenced planning description is context or a separate service; hold identity mapping.'),
42:('SERVICE_SCOPE','Building-naming request and explicit naming appeal.','Propose naming-request/appeal paper history; use an approved service code without inventing one.'),
43:('SERVICE_SCOPE','Naming requests concern materially different industrial components and stored lots.','Retain separate candidate identities pending naming/phase scope review.'),
44:('RELATED_ACTIONS','Original planning proposal and amendment to approval conditions.','Represent condition-amendment request separately from a new technical application unless rules require one.'),
45:('SEPARATE_IDENTITY_REVIEW','Original industrial development versus fire-related rebuild/alteration; differing stored lots.','Review predecessor/new-submission versus amendment identity; preserve both histories.'),
46:('SEPARATE_IDENTITY_REVIEW','Industrial addition/alteration scopes differ with disjoint stored lots.','Confirm parcel conversion/plan lineage or separate applications before common-parent selection.'),
47:('RELATED_ACTIONS','Rights/ownership-transfer request and underlying industrial proposal.','Keep administrative request evidence distinct; never rewrite historical party ownership from this paper alone.'),
48:('PAPER_HISTORY','Near-identical roof proposal on equal stored lots at different dates.','Paper-history candidate; verify actual meeting sequence and revision/decision evidence.'),
49:('RELATED_ACTIONS','Development-charge recalculation request and land-surrender/re-alienation proposal with overlapping extent.','Model distinct financial/land actions and subject links; confirm application and case boundaries.'),
50:('APPEAL_PAPERS','Commercial proposal with an appeal/amendment signal.','Propose linked appeal/plan-revision papers; confirm whether a new application was formally submitted.'),
51:('APPEAL_PAPERS','Substation proposal and appeal against a financial contribution.','Keep financial appeal paper distinct from authoritative settlement or application approval.'),
52:('APPEAL_PAPERS','Related mixed-development descriptions across a long interval, with appeal signal.','Hold automatic parent choice; verify original decision, revised scope and intervening application history.'),
53:('APPEAL_PAPERS','Residential proposal and appeal signal with equal stored lots.','Propose linked appeal paper after original decision and extent are verified.'),
54:('PAPER_HISTORY','Similar development descriptions and equal stored lot sets.','Paper-history candidate; retain all source dates and verify no fresh submission occurred.'),
55:('PAPER_HISTORY','Identical source titles in different years; one brief unextracted.','Repeated-paper candidate only; verify duplicate/re-presentation versus renewal/new submission and recover evidence.'),
56:('PAPER_HISTORY','Identical appeal titles across years; one brief extraction error.','Preserve both paper identities; repair evidence discovery before choosing duplicate/re-presentation or new appeal.'),
57:('SEPARATE_IDENTITY_REVIEW','Large housing scheme versus single-house alteration with disjoint stored lots.','Highest-priority reference collision review; keep separate unless original source establishes correction.'),
58:('APPEAL_PAPERS','Residential block proposal with appeal signal and equal stored lots.','Propose appeal paper history after identifying challenged decision and current scope.'),
59:('SEPARATE_IDENTITY_REVIEW','Different phases/component scopes and condition-exemption request; stored lots differ.','Review related phase applications rather than assume one application from the common project reference.'),
60:('APPEAL_PAPERS','Mixed-development proposal and parking/access-condition appeal.','Propose linked technical-condition appeal paper; preserve original approval and requested variation.'),
61:('RELATED_ACTIONS','Development proposal and request to divide into phases.','Model phase-division request/decision as distinct evidence; determine if it creates related application identity.'),
62:('RELATED_ACTIONS','Three papers cover exemption, phase division and amendment to phase approval.','Keep three distinct request/event roles; review relationships and affected decisions without selecting latest paper as master.'),
63:('SEPARATE_IDENTITY_REVIEW','Withdrawal versus development proposal; stored lots differ and one brief is unreadable/empty.','Hold all identity/outcome promotion; recover withdrawal evidence and verify its actual target.'),
64:('APPEAL_PAPERS','Similar development proposal with appeal signal.','Propose appeal paper relationship after reviewing original decision and requested conditions.'),
65:('RELATED_ACTIONS','Commercial proposal and explicit withdrawal on equal stored lots.','Add withdrawal request/event only with verified target/effective date; retain earlier application history.'),
66:('RELATED_ACTIONS','Additional conditions and layout-amendment/appeal papers refer to earlier committee decisions.','Model distinct condition/plan assertions pinned to decision versions; no latest-paper overwrite.'),
67:('APPEAL_PAPERS','Facility proposal and request to substitute a financial contribution.','Propose condition-variation appeal paper; Kewangan remains authority for any settlement.'),
68:('SEPARATE_IDENTITY_REVIEW','Base development and phase-division descriptions differ with partially distinct lot sets.','Review scope-specific related applications; retain current identities pending parcel/source lineage.'),
69:('RELATED_ACTIONS','Condition-cancellation request and land-surrender action with overlapping lot sets.','Model separate obligation/land actions; verify the subject decision and actual legal effect.'),
70:('APPEAL_PAPERS','Similar hotel change-of-use descriptions with appeal signal.','Propose appeal/re-presentation paper history; verify same premise and source decision.'),
71:('SEPARATE_IDENTITY_REVIEW','Terrace versus semi-detached premise descriptions and differing stored lots.','Review separate premises/applications versus source description error before linking identity.'),
}


def norm(value):
    return re.sub(r'\s+', ' ',value or '').strip().upper()


def build(data):
    assert len(data['groups'])==71 and set(ASSESSMENTS)==set(range(1,72))
    cohort=[(g['candidate_pmh_id'],sorted(g['application_ids'])) for g in data['groups']]
    digest=hashlib.sha256(json.dumps(cohort,separators=(',',':')).encode()).hexdigest()
    if digest != REVIEWED_COHORT_SHA256:
        raise ValueError('Unreviewed cohort or changed ordering; never reuse these manual dispositions on another group set.')
    by_id={a['id']:a for a in data['applications']}
    assert len(by_id)==144 and {i for _,ids in cohort for i in ids}==set(by_id)
    lots=defaultdict(set)
    for lot in data['lots']:
        lots[lot['application_id']].add(tuple(norm(lot[k]) for k in ['lot_number','section','mukim','district']))
    public,private=[],[]
    for number,group in enumerate(data['groups'],1):
        members=[by_id[key] for key in group['application_ids']]
        sets=[lots[key] for key in group['application_ids']]
        relation='equal_stored_sets' if all(s==sets[0] for s in sets) else ('disjoint_stored_sets' if not set.intersection(*sets) else 'overlapping_stored_sets')
        bucket,rationale,fix=ASSESSMENTS[number]
        hold=any(a['brief_extraction_status']!='extracted' for a in members)
        row=dict(group_label=f'G{number:03d}',member_count=len(members),proposed_route=bucket,
                 evidence_summary=rationale,stored_lot_comparison=relation,additional_brief_evidence_hold=hold,
                 proposed_fix=fix,review_status='PROPOSED_PENDING_JPBD',canonical_application_id='',uid_action='NONE',
                 required_confirmation='Original file/decision and submission lineage; paper purpose; service identity; approved canonical/related disposition',
                 owner='Perancang + MIDR data steward')
        public.append(row)
        private.append(dict(**row,pmh_id=group['candidate_pmh_id'],members=members))
    summary=dict(review_date=data['review_date'],groups=len(public),application_records=sum(r['member_count'] for r in public),
                 route_counts=dict(Counter(r['proposed_route'] for r in public)),
                 route_application_counts=dict(Counter(b for r in public for b in [r['proposed_route']]*r['member_count'])),
                 stored_lot_comparison_counts=dict(Counter(r['stored_lot_comparison'] for r in public)),
                 groups_with_brief_evidence_hold=[r['group_label'] for r in public if r['additional_brief_evidence_hold']],
                 dependency_rows={d['table']:sum(int(c['rows']) for c in d['counts']) for d in data['dependencies'] if d['counts']},
                 document_rows=len(data['documents']),polymorphic_application_audit_rows=sum(int(r['rows']) for r in data['polymorphic_audit_counts']),
                 brief_extraction_states=dict(Counter(a['brief_extraction_status'] or 'not_recorded' for a in data['applications'])),
                 approved_dispositions=0,database_records_changed=0)
    return public,private,summary


def main():
    root=Path(__file__).resolve().parents[1]
    path=Path(sys.argv[1]).resolve()
    if not path.is_relative_to(root/'output'):
        raise SystemExit('Private evidence must remain under ignored output/.')
    data=json.loads(path.read_text(encoding='utf-8-sig'))
    assert data['transaction']['read_only']=='on' and data['transaction']['isolation']=='repeatable read'
    public,private,summary=build(data)
    summary['evidence_sha256']=hashlib.sha256(path.read_bytes()).hexdigest()
    folder=root/'docs/data-governance'
    with (folder/'pkm-group-proposed-dispositions-perancang.csv').open('w',encoding='utf-8',newline='') as f:
        w=csv.DictWriter(f,fieldnames=list(public[0])); w.writeheader(); w.writerows(public)
    (folder/'pkm-paper-review-summary.json').write_text(json.dumps(summary,indent=2)+'\n',encoding='utf-8')
    (path.parent/'private-group-dispositions.json').write_text(json.dumps(private,indent=2,ensure_ascii=False)+'\n',encoding='utf-8')
    print(json.dumps(summary,indent=2))


if __name__=='__main__':
    main()
