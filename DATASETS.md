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

Not used (yet):

- **Garbage Classification (12 classes)** on Kaggle: needs a Kaggle account. Download it
  yourself into `data/raw/garbage12/<class>/` and add a reader in `scripts/sources.py`.
- **EWasteNet / E-Waste Vision Dataset** (arXiv:2311.12823): the images are not published.

Licence notes:

- CC BY 4.0 and MIT allow commercial use with attribution.
- TACO's photos keep their Flickr uploaders' licences; check them before commercial use.
- The detector is trained with Ultralytics YOLO (AGPL-3.0); see `README.md`.

Photos from EcoCycle itself (`php artisan vision:export-training-data`) contain only the
image and its staff-confirmed category, never names or locations.
