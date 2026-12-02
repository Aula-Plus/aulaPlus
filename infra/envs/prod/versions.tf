terraform {
  required_version = ">= 1.10"

  required_providers {
    aws = {
      source  = "hashicorp/aws"
      version = "~> 6.0"
    }
    random = {
      source  = "hashicorp/random"
      version = "~> 3.6"
    }
  }

  # Bucket passed at init: -backend-config="bucket=aulaplus-tfstate-<ACCOUNT_ID>"
  backend "s3" {
    key          = "prod/terraform.tfstate"
    region       = "eu-west-1"
    encrypt      = true
    use_lockfile = true
  }
}

provider "aws" {
  region = "eu-west-1"
  default_tags {
    tags = { Project = "aulaplus", Environment = "prod", ManagedBy = "terraform" }
  }
}

# CloudFront only accepts ACM certificates from us-east-1. Nothing else runs there.
provider "aws" {
  alias  = "us_east_1"
  region = "us-east-1"
  default_tags {
    tags = { Project = "aulaplus", Environment = "prod", ManagedBy = "terraform" }
  }
}
