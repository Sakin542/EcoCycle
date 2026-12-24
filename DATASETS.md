# Training data and credits

EcoCycle's waste models are trained on these public datasets. Each is used under its
licence; CC BY 4.0 requires this credit. The images are **not** stored in this repository:
`python scripts/download_datasets.py` fetches them into `ml/data/raw/` (git-ignored).

| Folder | Dataset | Licence | Used for | How its labels are mapped |
| --- | --- | --- | --- | --- |
| `trashnet` | Gary Thung & Mindy Yang, **TrashNet** — <https://github.com/garythung/trashnet> (Hugging Face mirror `garythung/trashnet`) | MIT | classifier | cardboard/paper → paper, glass, metal, plastic, trash → general waste |
| `taco` | Pedro F. Proença & Pedro Simões, **TACO: Trash Annotations in Context** — <https://github.com/pedropro/TACO>, arXiv:2003.06975 | toolkit MIT; photos from Flickr under their uploaders' terms | detector, classifier crops | 60 litter classes → EcoCycle items (`taxonomy.taco_item`) |
| `codd` | **Construction and Demolition Waste Object Detection Dataset (CODD)**, v3 — <https://data.mendeley.com/datasets/wds85kt64j/3> (DOI 10.17632/wds85kt64j.3) | CC BY 4.0 | detector, classifier | brick/concrete/tile/stone → rubble, wood, gypsum/foam/pipes → other construction |
| `bwisd` | **Bangladesh Waste Instance Segmentation Dataset (BWISD)**, v1 — <https://data.mendeley.com/datasets/9s7tbyg9h2/1> | CC BY 4.0 | detector, classifier crops | glass, metal, paper, paperboard, plastic, non-woven bag |
| `dhaka` | **Automatic waste management dataset**, v2 — <https://data.mendeley.com/datasets/d4vsy9c9wk/2> | CC BY 4.0 | classifier | glass, organic, paper, plastic, leather → general waste |
| `bdwaste` | **BDWaste: A comprehensive image dataset of digestible and indigestible waste in Bangladesh**, v1 — <https://data.mendeley.com/datasets/96g5pgfnfw/1> (paper: Data in Brief 2024, PMC10879810) | CC BY 4.0 | classifier | 21 classes → categories (`taxonomy.BDWASTE`) |
| `bd_ewaste` | **Custom Bangladeshi E-Waste Image Dataset for Object Detection and Recognition**, v1 — <https://data.mendeley.com/datasets/77383kmdnw/1> | CC BY 4.0 | detector, classifier crops | batteries, medical waste, light bulbs → hazardous; PCB, phones, keyboards, mice → e-waste |
| `bd_food` | **An image dataset for food waste in Bangladesh**, v1 — <https://data.mendeley.com/datasets/w68f9w6jmm/1> | CC BY 4.0 | classifier | all → organic |
| `realwaste` | Sam Single, Saeid Iranmanesh & Raad Raad, **RealWaste** (2023), UCI Machine Learning Repository dataset 908 — <https://archive.ics.uci.edu/dataset/908/realwaste> | CC BY 4.0 | classifier (Step 18 follow-up); its **Plastic** folder (921 photos) also for the experimental plastic grader, graded A/B/C by the owner by hand | cardboard, paper → paper; food organics, vegetation → organic; glass; metal; plastic; miscellaneous trash, textile trash → general waste |
| `coxs_bazar` | **Plastic Waste Detection on Cox's Bazar Sea Beach**, v3 — <https://data.mendeley.com/datasets/bdzg4tjy63/3> | CC BY 4.0 | detector, classifier crops (Step 18 follow-up) | bottle → plastic bottle; polythene, bag → plastic bag; cup, straw, spoon, bottle cap → other plastic; packet, rope, net → general trash; toy, sunglass, others, fishing item skipped and every image showing one left out. Its own train/valid/test split is kept; one photo found in both train and test and two back-to-back shots across train/valid are left out of training. |
| `etid` | A. N. Sayed, M. M. Hossen, T. Jano, R. Hamila, F. Bensaali, F. Touati & I. Varlamis, **E-Tadweer Image Dataset v2 (ETID-v2)** — <https://data.mendeley.com/datasets/bndsgcspbx/2> | CC BY 4.0 (its external images: CC BY 4.0, CC0 1.0 or CDLA-Permissive-1.0, credited in the dataset's README.txt, which travels with the download) | classifier (Step 18 follow-up) | battery, light bulb → hazardous; the other 21 classes (components, devices, cables, panels, ...) → e-waste |
| `plitter` | Sriram Reddy Mandhati, Lakmal Deshapriya, Chatura Lavanga Mendis, Kavinda Gunasekara, Frank Yrle & Angsana Chaksan (Asian Institute of Technology), **pLitterStreet - Street Level Plastic Litter Detection Dataset**, v1.0.0 (2022), Zenodo — <https://zenodo.org/records/8288500> (DOI 10.5281/zenodo.8288500) | CC BY 4.0 (<https://creativecommons.org/licenses/by/4.0/>) | tested, not used in the installed model (detector candidate rejected December 2026; see ML.md) | bottle → plastic bottle; plastic bag → plastic bag; straw, cup → other plastic; sachet, rope, face mask → general trash. "Litter" (no material), "pile" and "trash bin" are not used, and every photo with such a box is left out (owner's choice): 1,314 of 13,064 labelled photos, its own train/val/test split kept, no near-identical photos across the parts. |

Not used (yet):

- **Garbage Classification (12 classes)** on Kaggle: needs a Kaggle account. Download it
  yourself into `data/raw/garbage12/<class>/` and add a reader in `scripts/sources.py`.
- **EWasteNet / E-Waste Vision Dataset** (arXiv:2311.12823): the images are not published.
- **ZeroWaste**: non-commercial licence, so not used.
- **WaDaBa** (plastic grading photos): password-protected download; not used unless you place it
  in `data/raw/wadaba/` yourself.

Licence notes:

- CC BY 4.0, CC0 and MIT allow commercial use with attribution (CC0 needs none).
- CDLA-Permissive-1.0 (one ETID-v2 source): if you share the data, include the licence text or a link
  to <https://cdla.io/permissive-1-0/>.
- TACO's photos keep their Flickr uploaders' licences; check them before commercial use.
- The detector is trained with Ultralytics YOLO (AGPL-3.0); see `README.md`.

Photos from EcoCycle itself (`php artisan vision:export-training-data`) contain only the
image and its staff-confirmed category, never names or locations.

## Grading photos (A / B / C)

No public dataset is used for quality grades. A grade model is trained only from photos graded by people:
center photos exported from EcoCycle (`php artisan vision:export-grading-data`, staff grades only, AI
suggestions never used as grades) and your own graded photos imported with
`ml/scripts/import_grading_photos.py` (see `grading-photo-guide.md`). Each photo's source is recorded in
`data/grading/labels.csv`. Neither set is stored in this repository.
