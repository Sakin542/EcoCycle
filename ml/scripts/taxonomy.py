"""EcoCycle's labels and how every source dataset's labels map onto them.

Categories (classifier) are the nine STEP 07 waste categories, by slug.
Items (detector) are things the detector draws boxes around; each item belongs
to exactly one category, so a detection can be turned into a category too.
"""

CATEGORIES = ["construction", "e-waste", "general-waste", "glass", "hazardous", "metal", "organic", "paper", "plastic"]

# Detector items -> category. Order defines the YOLO class ids.
ITEMS = {
    "plastic_bottle": "plastic",
    "plastic_bag": "plastic",
    "plastic_other": "plastic",
    "metal": "metal",
    "glass": "glass",
    "paper": "paper",
    "organic": "organic",
    "battery": "hazardous",
    "medical_waste": "hazardous",
    "light_bulb": "hazardous",
    "electronics": "e-waste",
    "circuit_board": "e-waste",
    "rubble": "construction",
    "wood": "construction",
    "construction_other": "construction",
    "general_trash": "general-waste",
}
ITEM_NAMES = list(ITEMS)

# --- whole-image classification sources: folder/class name -> category ---------

TRASHNET = {"cardboard": "paper", "paper": "paper", "glass": "glass", "metal": "metal", "plastic": "plastic", "trash": "general-waste"}

DHAKA = {"glass": "glass", "leather": "general-waste", "organic": "organic", "paper": "paper", "plastic": "plastic"}

BDWASTE = {
    # digestible
    "banana peel": "organic", "egg shell": "organic", "fish ash": "organic", "lemon peel": "organic", "mango peel": "organic",
    "potato peel": "organic", "rice": "organic", "shell of malta": "organic", "sugarcane husk": "organic",
    "coffee cup": "paper", "paper": "paper",
    # indigestible
    "bottle": "plastic", "cane": "metal", "chips packet": "general-waste", "empty medicine packet": "hazardous",
    "glass": "glass", "glaves": "general-waste", "mask": "general-waste", "pastic": "plastic", "polythene": "plastic",
    "wire": "e-waste",
}

# RealWaste (UCI 908, CC BY 4.0): folder -> category, as decided in Step 18 follow-up.
REALWASTE = {
    "cardboard": "paper", "paper": "paper", "food organics": "organic", "vegetation": "organic",
    "glass": "glass", "metal": "metal", "plastic": "plastic",
    "miscellaneous trash": "general-waste", "textile trash": "general-waste",
}

# ETID-v2 (Mendeley bndsgcspbx v2, CC BY 4.0; its sources are CC BY 4.0, CC0 or CDLA-Permissive-1.0).
# Mapping approved by the owner (Step 18 follow-up): batteries and bulbs are hazardous, like the detector's items.
ETID_HAZARDOUS = {"battery", "light bulb"}


def etid_category(folder: str) -> str:
    return "hazardous" if folder.lower() in ETID_HAZARDOUS else "e-waste"


# --- detection sources: label -> item --------------------------------------------

BD_EWASTE = {
    "Battery_Waste": "battery", "Glass_Waste": "glass", "Keyboard": "electronics", "Light_Bulb": "light_bulb",
    "Medical_Waste": "medical_waste", "Metal_Waste": "metal", "Mobile": "electronics", "Mouse": "electronics",
    "Organic_Waste": "organic", "PCB": "circuit_board", "Paper_Waste": "paper", "Plastic_Waste": "plastic_other",
}

BWISD = {
    "Glass": "glass", "Metal": "metal", "Non-Woven-Shopping-Bag": "plastic_bag", "Paper": "paper",
    "Paperboard": "paper", "Plastic": "plastic_other",
}

CODD = {
    "brick": "rubble", "concrete": "rubble", "tile": "rubble", "stone": "rubble", "gypsum_board": "construction_other",
    "foam": "construction_other", "pipes": "construction_other", "wood": "wood", "plastic": "plastic_other",
    "general_w": "general_trash",
}

# Cox's Bazar beach plastic (Mendeley bdzg4tjy63 v3, CC BY 4.0). Mapping approved by the owner (Step 18 follow-up):
# snack packets count as general trash, like TACO's crisp packets. Unclear classes are skipped, and every
# image that shows one is left out, so the detector is never taught that such an object is background.
COXS_BAZAR = {
    "bottle": "plastic_bottle", "polythene": "plastic_bag", "bag": "plastic_bag",
    "cup": "plastic_other", "straw": "plastic_other", "spoon": "plastic_other", "bottle_cap": "plastic_other",
    "packet": "general_trash", "rope": "general_trash", "net": "general_trash",
}
COXS_BAZAR_SKIP = {"toy", "sunglass", "others", "fishing_item"}

# pLitterStreet (Zenodo 8288500, CC BY 4.0). Mapping approved by the owner (Step 18 follow-up). Only photos with
# a mapped class and NO "litter" (no material), "pile" or "trash bin" box are used, so nothing unmapped is ever
# taught as background.
PLITTER = {
    "bottle": "plastic_bottle", "plastic bag": "plastic_bag", "straw": "plastic_other", "cup": "plastic_other",
    "sachet": "general_trash", "rope": "general_trash", "face mask": "general_trash",
}
PLITTER_SKIP = {"litter", "pile", "trash bin"}


def taco_item(name: str, supercategory: str) -> str | None:
    """Maps one of TACO's 60 litter categories to an EcoCycle item."""
    n, s = name.lower(), supercategory.lower()
    if "battery" in n:
        return "battery"
    if "glass" in n:
        return "glass"
    if s in {"can", "scrap metal", "pop tab", "aluminium foil"} or "metal" in n or "aerosol" in n or "drink can" in n:
        return "metal"
    if s == "food waste":
        return "organic"
    if n in {"crisp packet", "tissues"} or s in {"cigarette", "styrofoam piece", "unlabeled litter", "shoe", "rope & strings", "blister pack"} or "foam" in n:
        return "general_trash"
    if s in {"paper", "paper bag", "carton"} or "paper" in n or "carton" in n or "cardboard" in n or "pizza box" in n:
        return "paper"
    if "plastic bottle" in n:
        return "plastic_bottle"
    if s == "plastic bag & wrapper" or "film" in n or "bag" in n:
        return "plastic_bag"
    if "plastic" in n or s in {"plastic container", "plastic utensils", "plastic glooves", "straw", "lid", "bottle cap", "cup", "squeezable tube", "other plastic", "bottle"}:
        return "plastic_other"
    return None
